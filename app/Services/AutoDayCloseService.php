<?php

namespace App\Services;

use App\Models\CashShift;
use App\Models\DailyClosing;
use Carbon\CarbonImmutable;

/**
 * Closes, for the store whose tenancy is initialized, the business days nobody worked on: a day with no shift at all is
 * closed by the system once the store's closing time (a setting, 22:00 unless changed) has passed. A day that had a shift
 * is closed by an admin as before, since only a person can settle its cash.
 *
 * It looks at today and the few days before it, so a day is still closed when the scheduler was down at its closing time or
 * the closing time is just before midnight and the run comes after it.
 */
class AutoDayCloseService
{
    /** How many days before today are still checked, for a closing that was missed. */
    private const CATCH_UP_DAYS = 3;

    public function __construct(
        private readonly StoreSettingService $settings,
        private readonly DailyClosingService $dailyClosings,
    ) {}

    /**
     * @return int how many days were closed by this run
     */
    public function run(CarbonImmutable $now): int
    {
        if (! $this->settings->isDayClosedAutomatically()) {
            return 0;
        }

        $closedCount = 0;

        foreach ($this->untouchedDatesDue($now) as $date) {
            if ($this->dailyClosings->closeIfNoShift($date)) {
                $closedCount++;
            }
        }

        return $closedCount;
    }

    /**
     * The days that are past their closing time and have neither a closing row nor a shift yet. The check is repeated
     * under lock when a day is closed; this only keeps the quiet run (every few minutes) from locking the registers for
     * days that are settled.
     *
     * @return list<CarbonImmutable>
     */
    private function untouchedDatesDue(CarbonImmutable $now): array
    {
        $today = $now->startOfDay();
        $isTodayDue = $now->greaterThanOrEqualTo($today->setTimeFromTimeString($this->settings->autoCloseDayTime()));

        $candidates = collect(range($isTodayDue ? 0 : 1, self::CATCH_UP_DAYS))
            ->map(fn (int $daysAgo): CarbonImmutable => $today->subDays($daysAgo));

        $candidateTexts = $candidates->map(fn (CarbonImmutable $date): string => $date->toDateString())->all();

        $settledTexts = DailyClosing::query()->whereIn('business_date', $candidateTexts)->pluck('business_date')
            ->merge(CashShift::query()->whereIn('business_date', $candidateTexts)->pluck('business_date'))
            ->map(fn ($date): string => $date->toDateString())
            ->unique();

        return $candidates->reject(fn (CarbonImmutable $date): bool => $settledTexts->contains($date->toDateString()))->values()->all();
    }
}
