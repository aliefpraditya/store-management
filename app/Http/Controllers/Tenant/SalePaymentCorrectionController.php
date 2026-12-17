<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\Permission;
use App\Exceptions\SalePaymentCorrectionException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureUserCanAccessStore;
use App\Http\Requests\Tenant\CorrectSalePaymentRequest;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SalePaymentCorrection;
use App\Models\Store;
use App\Services\SalePaymentCorrectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The tool for changing the payment method of a receipt the cashier picked wrongly: look the receipt up by its number,
 * then move one of its payments to the right method. For Super Admin and whoever was given the permission.
 */
class SalePaymentCorrectionController extends Controller
{
    private const RECENT_LIMIT = 10;

    private const SUGGESTION_LIMIT = 10;

    public function __construct(private readonly SalePaymentCorrectionService $corrections) {}

    public function index(Request $request): Response
    {
        $number = $request->string('number')->trim()->toString();
        $sale = $number === '' ? null : $this->corrections->findByNumber($number);

        return Inertia::render('Tenant/Tools/PaymentCorrections', [
            'number' => $number,
            'suggestions_url' => route('tenant.payment-corrections.suggestions', ['tenant' => tenant('code')]),
            'is_not_found' => $number !== '' && $sale === null,
            'sale' => $sale === null ? null : $this->saleView($request, $sale),
            'recent' => $this->corrections->recent(self::RECENT_LIMIT)->map(fn (SalePaymentCorrection $correction): array => $this->correctionRow($correction, $correction->sale->number))->all(),
        ]);
    }

    /**
     * Receipts whose number contains `?q=`, for the type-ahead of the search field.
     */
    public function suggestions(Request $request): JsonResponse
    {
        $sales = $this->corrections->suggest($request->string('q')->toString(), self::SUGGESTION_LIMIT);

        return response()->json([
            'data' => $sales->map(fn (Sale $sale): array => [
                'number' => $sale->number,
                'sold_at' => $sale->sold_at->toIso8601String(),
                'cashier_name' => $sale->cashier_name,
                'total' => $sale->total,
                'status' => $sale->status->value,
                'status_label' => $sale->status->label(),
                'methods' => $sale->payments->map(fn (SalePayment $payment): string => $payment->method->label())->unique()->values()->all(),
            ])->values(),
        ]);
    }

    public function store(CorrectSalePaymentRequest $request, Sale $sale): RedirectResponse
    {
        try {
            $this->corrections->correct($sale, $request->integer('payment_id'), $request->newMethod(), $request->user(), $request->validated('reason'));
        } catch (SalePaymentCorrectionException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Metode bayar nota diubah.');
    }

    /**
     * @return array<string, mixed>
     */
    private function saleView(Request $request, Sale $sale): array
    {
        /** @var Store $store */
        $store = tenant();

        return [
            'id' => $sale->id,
            'number' => $sale->number,
            'sold_at' => $sale->sold_at->toIso8601String(),
            'cashier_name' => $sale->cashier_name,
            'customer_name' => $sale->customer_name,
            'status' => $sale->status->value,
            'status_label' => $sale->status->label(),
            'total' => $sale->total,
            'change_amount' => $sale->change_amount,
            'shift_label' => "{$sale->register->name} · shift {$sale->cashShift->status->label()}",
            ...$this->corrections->describe($sale),
            'history' => $this->corrections->historyOf($sale)->map(fn (SalePaymentCorrection $correction): array => $this->correctionRow($correction, $sale->number))->all(),
            'show_url' => EnsureUserCanAccessStore::grants($request, Permission::SalesView) ? route('tenant.sales.show', ['tenant' => $store->code, 'sale' => $sale->id]) : null,
            'correct_url' => route('tenant.payment-corrections.store', ['tenant' => $store->code, 'sale' => $sale->id]),
        ];
    }

    /**
     * @return array{id: int, sale_number: string, from_label: string, to_label: string, amount: string, reason: string, corrected_by_name: string, corrected_at: string}
     */
    private function correctionRow(SalePaymentCorrection $correction, string $saleNumber): array
    {
        return [
            'id' => $correction->id,
            'sale_number' => $saleNumber,
            'from_label' => $correction->from_method->label(),
            'to_label' => $correction->to_method->label(),
            'amount' => $correction->amount,
            'reason' => $correction->reason,
            'corrected_by_name' => $correction->corrected_by_name,
            'corrected_at' => $correction->created_at->toIso8601String(),
        ];
    }
}
