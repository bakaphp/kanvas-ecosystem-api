<?php

declare(strict_types=1);

namespace Kanvas\Companies\Support;

use Carbon\Carbon;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Companies\Models\Companies;
use Yasumi\Yasumi;

/**
 * A company's opening hours, asked about any instant: now for the agents and the follow-up gates,
 * a message's own time for the reporting split. The one reading of `work_hours`, `working_days` and
 * `working_holiday_days`.
 *
 * `work_hours` comes in two shapes: a weekly map (`{"Monday": "09:00 - 17:00", "Sunday": "closed"}`)
 * or one window for every day (`{"opens_at_local": "09:00", "closes_at_local": "21:00"}`). A US
 * public holiday (and Christmas Eve) is closed unless the company lists it in `working_holiday_days`.
 *
 * Past instants are judged against today's settings: the schedule keeps no history.
 */
final class BusinessHours
{
    private const array DAY_NAMES = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    private ?array $weeklyHours = null;
    private ?array $simpleHours = null;
    private array $workingDays;
    private array $observedHolidays;
    private string $timezone;

    /**
     * @param string $fallbackTimezone used when the company's own timezone is missing or unusable
     */
    public function __construct(
        Companies $company,
        string $fallbackTimezone = 'UTC'
    ) {
        $this->timezone = $company->getTimezone() ?? $fallbackTimezone;

        $hours = $company->get(ConfigurationEnum::WORKING_HOURS->value);
        $hours = is_array($hours) ? $hours : [];

        if ($this->looksLikeWeeklyMap($hours)) {
            $this->weeklyHours = $hours;
        } elseif ($hours !== []) {
            $this->simpleHours = $hours;
        }

        $workingDays = $company->get(ConfigurationEnum::WORKING_DAYS->value);
        $this->workingDays = array_values(array_unique(array_filter(array_map(
            fn (mixed $day): string => $this->normalizeDayName((string) $day),
            is_array($workingDays) ? $workingDays : []
        ))));

        $holidays = $company->get(ConfigurationEnum::WORKING_HOLIDAY_DAYS->value);
        $this->observedHolidays = is_array($holidays) ? $holidays : [];
    }

    public function timezone(): string
    {
        return $this->timezone;
    }

    public function hasSchedule(): bool
    {
        return $this->weeklyHours !== null || $this->simpleHours !== null;
    }

    public function local(Carbon $at): Carbon
    {
        return $at->copy()->setTimezone($this->timezone);
    }

    public function isOpenAt(Carbon $at, bool $honourHolidays = true): bool
    {
        $local = $this->local($at);

        if ($honourHolidays && $this->holidayOn($local)['is_observed_holiday']) {
            return false;
        }

        if (! $this->isWorkingDay($local)) {
            return false;
        }

        [$opensAt, $closesAt] = $this->openCloseOn($local);

        return $opensAt !== null && $closesAt !== null && $local->between($opensAt, $closesAt, true);
    }

    /**
     * @return array{0: Carbon|null, 1: Carbon|null} the day's opening and closing, on the company's clock
     */
    public function openCloseOn(Carbon $at): array
    {
        $local = $this->local($at);

        if ($this->simpleHours !== null) {
            return [
                $this->makeTime($local, (string) ($this->simpleHours['opens_at_local'] ?? '09:00:00')),
                $this->makeTime($local, (string) ($this->simpleHours['closes_at_local'] ?? '21:00:00')),
            ];
        }

        if ($this->weeklyHours === null) {
            return [null, null];
        }

        $hours = $this->weeklyHourFor($local->englishDayOfWeek);

        if ($hours === null || trim($hours) === '' || ! str_contains($hours, '-')) {
            return [null, null];
        }

        [$open, $close] = array_map('trim', explode('-', $hours, 2));

        return [$this->makeTime($local, $open), $this->makeTime($local, $close)];
    }

    /**
     * @return array{is_holiday: bool, is_observed_holiday: bool, holiday_name: string|null}
     *                                                                                      `is_observed_holiday` means the company is closed for it
     */
    public function holidayOn(Carbon $at): array
    {
        $local = $this->local($at);
        $holidayName = null;

        foreach (Yasumi::create('USA', $local->year) as $holiday) {
            if ($holiday->format('Y-m-d') === $local->format('Y-m-d')) {
                $holidayName = $holiday->getName();

                break;
            }
        }

        if ($local->format('m-d') === '12-24') {
            $holidayName = 'Christmas Eve';
        }

        return [
            'is_holiday' => $holidayName !== null,
            'is_observed_holiday' => $holidayName !== null && ! in_array($holidayName, $this->observedHolidays, true),
            'holiday_name' => $holidayName,
        ];
    }

    /**
     * The next opening after `$at`, within two weeks; `$at` itself when none is found.
     */
    public function nextOpenAfter(Carbon $at): Carbon
    {
        $local = $this->local($at);
        [$todayOpen, $todayClose] = $this->openCloseOn($local);

        if (! $this->holidayOn($local)['is_observed_holiday']
            && $this->isWorkingDay($local)
            && $todayOpen !== null
            && $todayClose !== null
            && $local->lt($todayOpen)) {
            return $todayOpen->copy();
        }

        $cursor = $local->copy()->addDay();

        for ($i = 0; $i < 14; $i++) {
            if (! $this->holidayOn($cursor)['is_observed_holiday'] && $this->isWorkingDay($cursor)) {
                [$open, $close] = $this->openCloseOn($cursor);

                if ($open !== null && $close !== null) {
                    return $open->copy();
                }
            }

            $cursor->addDay();
        }

        return $local;
    }

    private function isWorkingDay(Carbon $local): bool
    {
        return $this->workingDays === []
            || in_array($this->normalizeDayName($local->englishDayOfWeek), $this->workingDays, true);
    }

    private function weeklyHourFor(string $dayName): ?string
    {
        foreach ($this->weeklyHours ?? [] as $day => $hours) {
            if ($this->normalizeDayName((string) $day) === $dayName) {
                return is_string($hours) ? $hours : null;
            }
        }

        return null;
    }

    private function normalizeDayName(string $day): string
    {
        $day = strtolower(trim($day));

        foreach (self::DAY_NAMES as $name) {
            if (strtolower($name) === $day) {
                return $name;
            }
        }

        return ucfirst($day);
    }

    private function looksLikeWeeklyMap(array $hours): bool
    {
        $keys = array_map(fn (mixed $key): string => $this->normalizeDayName((string) $key), array_keys($hours));

        return count(array_intersect($keys, self::DAY_NAMES)) >= 4;
    }

    /**
     * Settings carry "09:00", "9:00 AM" and "08:00:00" alike; a bare hour ("9") reads as 9:00.
     */
    private function makeTime(Carbon $local, string $time): Carbon
    {
        $time = trim($time);
        $time = match (true) {
            $time === '' => '00:00',
            ctype_digit($time) => $time . ':00',
            default => $time,
        };

        return Carbon::parse($local->format('Y-m-d') . ' ' . $time, $this->timezone);
    }
}
