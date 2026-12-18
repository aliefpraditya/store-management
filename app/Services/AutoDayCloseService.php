<?php

namespace App\Services;

use App\Models\DailyClosing;
use Carbon\CarbonImmutable;

/**
 * Closes, for the store whose tenancy is initialized, the business days that are settled: once the store's closing time
 * (a setting, 22:00 unless changed) has passed, a day whose checklist is clear (no shift at all, or every shift closed
 * and every cash difference, return and COD approval decided by a person) is closed by the system. A day with something
 * still open stays for an admin, and is picked up by a later run as soon as it is settled.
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

        foreach ($this->unclosedDatesDue($now) as $date) {
            if ($this->dailyClosings->isReadyToClose($date) && $this->dailyClosings->closeIfReady($date)) {
                $closedCount++;
            }
        }

        return $closedCount;
    }

    /**
     * The days that are past their closing time and have no closing row yet. The checks are repeated under lock when a
     * day is closed; this only keeps the quiet run (every few minutes) from locking the registers for days that are
     * settled or still have an open shift.
     *
     * @return list<CarbonImmutable>
     */
    private function unclosedDatesDue(CarbonImmutable $now): array
    {
        $today = $now->startOfDay();
        $isTodayDue = $now->greaterThanOrEqualTo($today->setTimeFromTimeString($this->settings->autoCloseDayTime()));

        $candidates = collect(range($isTodayDue ? 0 : 1, self::CATCH_UP_DAYS))
            ->map(fn (int $daysAgo): CarbonImmutable => $today->subDays($daysAgo));

        $candidateTexts = $candidates->map(fn (CarbonImmutable $date): string => $date->toDateString())->all();

        $closedTexts = DailyClosing::query()->whereIn('business_date', $candidateTexts)->pluck('business_date')
            ->map(fn ($date): string => $date->toDateString());

        return $candidates->reject(fn (CarbonImmutable $date): bool => $closedTexts->contains($date->toDateString()))->values()->all();
    }
}
