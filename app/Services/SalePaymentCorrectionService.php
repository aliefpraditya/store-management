<?php

namespace App\Services;

use App\Enums\CashShiftStatus;
use App\Enums\PaymentMethod;
use App\Enums\SaleStatus;
use App\Exceptions\SalePaymentCorrectionException;
use App\Models\CashShift;
use App\Models\DailyClosing;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SalePaymentCorrection;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Changing the method a receipt was paid with, for when the cashier picked the wrong one (Transfer instead of QRIS). Only
 * the method changes: the amount, the receipt total and the stock stay as they are. Every change is kept in
 * `sale_payment_corrections` with who made it and why.
 *
 * Only the money methods (cash, transfer, QRIS, EDC) are changed, and only on a completed receipt paid with nothing else:
 * COD, return credit and an order deposit each belong to a flow of their own. The figures of a closed business day are a
 * snapshot, so a day that is closed is left alone until it is reopened. Cash is also counted into the drawer of its shift,
 * so a payment is moved from or to cash only while that shift is still running.
 *
 * @phpstan-type MethodOption array{value: string, label: string, blocker: string|null}
 * @phpstan-type PaymentView array{id: int, method: string, method_label: string, amount: string, reference: string|null, options: list<MethodOption>}
 */
class SalePaymentCorrectionService
{
    public function findByNumber(string $number): ?Sale
    {
        return Sale::query()->with(['payments', 'cashShift', 'register'])->where('number', trim($number))->first();
    }

    /**
     * The newest receipts whose number contains what was typed, for the suggestions under the search field. Any status is
     * offered, so a voided receipt can be found and read, even though it cannot be changed.
     *
     * @return Collection<int, Sale>
     */
    public function suggest(string $typedNumber, int $limit): Collection
    {
        $term = trim($typedNumber);

        if ($term === '') {
            return new Collection;
        }

        return Sale::query()
            ->with('payments')
            ->where('number', 'like', LikePattern::contains($term))
            ->orderByDesc('sold_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * What the tool shows of a receipt: why none of it can be changed (null when it can), and for each payment the
     * methods it can move to, each with why it cannot. Needs `payments` and `cashShift` loaded.
     *
     * @return array{blocker: string|null, payments: list<PaymentView>}
     */
    public function describe(Sale $sale): array
    {
        $saleBlocker = $this->saleBlocker($sale);

        return [
            'blocker' => $saleBlocker?->getMessage(),
            'payments' => $sale->payments->map(fn (SalePayment $payment): array => [
                'id' => $payment->id,
                'method' => $payment->method->value,
                'method_label' => $payment->method->label(),
                'amount' => (string) $payment->amount,
                'reference' => $payment->reference,
                'options' => $this->optionsFor($sale, $payment, $saleBlocker),
            ])->values()->all(),
        ];
    }

    /**
     * @return Collection<int, SalePaymentCorrection>
     */
    public function recent(int $limit): Collection
    {
        return SalePaymentCorrection::query()->with('sale:id,number')->latest('id')->limit($limit)->get();
    }

    /**
     * @return Collection<int, SalePaymentCorrection>
     */
    public function historyOf(Sale $sale): Collection
    {
        return SalePaymentCorrection::query()->where('sale_id', $sale->id)->latest('id')->get();
    }

    /**
     * @throws SalePaymentCorrectionException
     */
    public function correct(Sale $sale, int $paymentId, PaymentMethod $newMethod, User $corrector, string $reason): SalePaymentCorrection
    {
        return DB::transaction(function () use ($sale, $paymentId, $newMethod, $corrector, $reason): SalePaymentCorrection {
            DailyClosing::lockAgainstClosing();

            $lockedSale = Sale::query()->with('payments')->lockForUpdate()->findOrFail($sale->id);
            $lockedSale->setRelation('cashShift', CashShift::query()->lockForUpdate()->findOrFail($lockedSale->cash_shift_id));

            $payment = $lockedSale->payments->firstWhere('id', $paymentId) ?? throw SalePaymentCorrectionException::paymentNotFound();

            $blocker = $this->saleBlocker($lockedSale) ?? $this->changeBlocker($lockedSale, $payment, $newMethod);

            if ($blocker !== null) {
                throw $blocker;
            }

            $correction = SalePaymentCorrection::query()->create([
                'sale_id' => $lockedSale->id,
                'sale_payment_id' => $payment->id,
                'from_method' => $payment->method,
                'to_method' => $newMethod,
                'amount' => $payment->amount,
                'reference_was' => $newMethod === PaymentMethod::Cash ? $payment->reference : null,
                'reason' => trim($reason),
                'corrected_by' => $corrector->id,
                'corrected_by_name' => $corrector->name,
            ]);

            $payment->forceFill([
                'method' => $newMethod,
                'reference' => $newMethod === PaymentMethod::Cash ? null : $payment->reference,
            ])->save();

            return $correction;
        });
    }

    /**
     * Why no payment of this receipt can be changed, or null. Needs `payments` loaded.
     */
    private function saleBlocker(Sale $sale): ?SalePaymentCorrectionException
    {
        return match (true) {
            $sale->status !== SaleStatus::Completed => SalePaymentCorrectionException::notCompleted($sale->status->label()),
            $sale->payments->contains(fn (SalePayment $payment): bool => ! in_array($payment->method, PaymentMethod::forCashier(), true)) => SalePaymentCorrectionException::notOnlyMoneyPayments(),
            DailyClosing::isClosedOn($sale->business_date) => SalePaymentCorrectionException::dayClosed($sale->business_date->format('d/m/Y')),
            default => null,
        };
    }

    /**
     * Why this payment cannot move to the new method, or null. Needs the `cashShift` of the receipt loaded.
     */
    private function changeBlocker(Sale $sale, SalePayment $payment, PaymentMethod $newMethod): ?SalePaymentCorrectionException
    {
        $isMovingFromCash = $payment->method === PaymentMethod::Cash;
        $isTouchingCash = $isMovingFromCash || $newMethod === PaymentMethod::Cash;

        return match (true) {
            ! in_array($newMethod, PaymentMethod::forCashier(), true) => SalePaymentCorrectionException::methodNotAllowed(),
            $newMethod === $payment->method => SalePaymentCorrectionException::sameMethod(),
            $isTouchingCash && $sale->cashShift->status !== CashShiftStatus::Open => SalePaymentCorrectionException::shiftNotOpen(),
            $isMovingFromCash && (float) $sale->change_amount > 0 => SalePaymentCorrectionException::paidWithChange(),
            default => null,
        };
    }

    /**
     * @return list<MethodOption>
     */
    private function optionsFor(Sale $sale, SalePayment $payment, ?SalePaymentCorrectionException $saleBlocker): array
    {
        $otherMethods = array_filter(PaymentMethod::forCashier(), fn (PaymentMethod $method): bool => $method !== $payment->method);

        return array_values(array_map(fn (PaymentMethod $method): array => [
            'value' => $method->value,
            'label' => $method->label(),
            'blocker' => ($saleBlocker ?? $this->changeBlocker($sale, $payment, $method))?->getMessage(),
        ], $otherMethods));
    }
}
