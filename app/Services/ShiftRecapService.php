<?php

namespace App\Services;

use App\Enums\CashShiftStatus;
use App\Enums\SaleStatus;
use App\Enums\ShiftDifferenceStatus;
use App\Exceptions\ExpenseException;
use App\Exceptions\ShiftException;
use App\Models\CashShift;
use App\Models\User;
use App\Services\Concerns\ResolvesListOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * The admin's view of the shifts: looking them up, and deciding on the cash difference of a shift waiting for review.
 * A shift whose count did not match only closes once the difference is decided: accepted, or left to the cashier (the report and
 * the cashier paying the money back are kept outside the system). The review goes one level up: a cashier's shift is decided by the
 * store's admin, a store admin's shift by the Super Admin, and a Super Admin decides their own. Nobody else decides the difference of a
 * shift they worked or closed themselves (the Super Admin excepted, since nobody stands above them).
 *
 * @phpstan-type RecapFilters array{from: string|null, to: string|null, status: string|null, difference: string|null, search: string|null, sort: string, direction: 'asc'|'desc'}
 */
class ShiftRecapService
{
    use ResolvesListOrder;

    /** The columns the recap can be sorted by, each with the direction it starts in. */
    private const SORT_COLUMNS = ['id' => 'desc', 'business_date' => 'desc', 'cashier_name' => 'asc', 'opened_at' => 'desc', 'sales_total' => 'desc', 'cash_difference' => 'desc', 'difference_status' => 'asc'];

    public function __construct(private readonly ExpenseService $expenseService) {}

    /**
     * The order the recap is in for what the address asked: newest shift first unless a column heading was pressed.
     *
     * @return array{sort: string, direction: 'asc'|'desc'}
     */
    public function orderFrom(mixed $sort, mixed $direction): array
    {
        return $this->resolveListOrder(self::SORT_COLUMNS, 'id', $sort, $direction);
    }

    /**
     * Newest shifts first unless sorted, with the count and total of their completed receipts.
     *
     * @param  RecapFilters  $filters
     * @return LengthAwarePaginator<int, CashShift>
     */
    public function paginate(array $filters, int $perPage): LengthAwarePaginator
    {
        return CashShift::query()
            ->with('register')
            ->withCount(['sales as sale_count' => fn (Builder $sales) => $sales->where('status', SaleStatus::Completed)])
            ->withSum(['sales as sales_total' => fn (Builder $sales) => $sales->where('status', SaleStatus::Completed)], 'total')
            ->when($filters['from'], fn (Builder $query, string $from) => $query->where('business_date', '>=', $from))
            ->when($filters['to'], fn (Builder $query, string $to) => $query->where('business_date', '<=', $to))
            ->when(CashShiftStatus::tryFrom((string) $filters['status']), fn (Builder $query, CashShiftStatus $status) => $query->where('status', $status))
            ->when(ShiftDifferenceStatus::tryFrom((string) $filters['difference']), fn (Builder $query, ShiftDifferenceStatus $difference) => $query->where('difference_status', $difference))
            ->when(filled($filters['search']), fn (Builder $query) => $query->where('cashier_name', 'like', LikePattern::contains($filters['search'])))
            ->orderBy($filters['sort'], $filters['direction'])
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function pendingDifferenceCount(): int
    {
        return CashShift::query()->where('difference_status', ShiftDifferenceStatus::PendingApproval)->count();
    }

    /**
     * Why the user may not decide the difference of the shift, or null when they may. The one place this rule lives, for the page's
     * buttons and for the decision itself.
     */
    public function decisionBlocker(User $user, CashShift $shift): ?ShiftException
    {
        return match (true) {
            $user->is_super_admin => null,
            $shift->cashier_id === $user->id => ShiftException::cannotDecideOwnShift(),
            $shift->closed_by === $user->id => ShiftException::cannotDecideShiftYouClosed(),
            $shift->isWorkedByReviewer() => ShiftException::onlySuperAdminDecidesAnAdminShift(),
            default => null,
        };
    }

    /**
     * Accepts the cash difference of a shift waiting for review, or leaves it to the cashier (`$isApproved` false, stored as
     * rejected), with the admin's note, and closes the shift either way.
     *
     * An approved shortage is booked as a store expense, so the store's books show the money that went missing. A shortage left
     * to the cashier is not: they pay it back outside the system. A surplus is not booked anywhere (R1 has no other income), and
     * it cannot be left to the cashier, since there is nothing for them to pay back.
     *
     * @throws ShiftException
     * @throws ExpenseException
     */
    public function decideDifference(CashShift $shift, User $admin, bool $isApproved, string $note): CashShift
    {
        return DB::transaction(function () use ($shift, $admin, $isApproved, $note): CashShift {
            $shift = CashShift::query()->lockForUpdate()->findOrFail($shift->id);

            if ($shift->difference_status !== ShiftDifferenceStatus::PendingApproval) {
                throw ShiftException::differenceNotPending($shift->difference_status->label());
            }

            $decisionBlocker = $this->decisionBlocker($admin, $shift);

            if ($decisionBlocker !== null) {
                throw $decisionBlocker;
            }

            $isShortage = (float) $shift->cash_difference < 0;

            if (! $isApproved && ! $isShortage) {
                throw ShiftException::surplusCannotBeLeftToCashier();
            }

            if ($isApproved && $isShortage) {
                $this->expenseService->recordShiftShortage($admin, $shift);
            }

            $shift->forceFill([
                'status' => CashShiftStatus::Closed,
                'closed_at' => $shift->closed_at ?? now(),
                'difference_status' => $isApproved ? ShiftDifferenceStatus::Approved : ShiftDifferenceStatus::Rejected,
                'difference_approved_by' => $admin->id,
                'difference_approved_at' => now(),
                'approval_note' => trim($note),
            ])->save();

            return $shift;
        });
    }
}
