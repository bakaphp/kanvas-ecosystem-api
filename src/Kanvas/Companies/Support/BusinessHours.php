<?php

declare(strict_types=1);

namespace Kanvas\Companies\Support;

use Baka\Support\Str;
use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Companies\Enums\SpecialDayTypeEnum;
use Kanvas\Companies\Models\Companies;
use Yasumi\Yasumi;

/**
 * A company's opening hours, asked about any instant: now for the agents and the follow-up gates,
 * a past moment for a report. The one reading of `work_hours`, `working_days`,
 * `working_holiday_days` and the closed dates in `special_days`.
 *
 * `work_hours` comes in two shapes: a weekly map (`{"Monday": "09:00 - 17:00", "Sunday": "closed"}`)
 * or one window for every day (`{"opens_at_local": "09:00", "closes_at_local": "21:00"}`). A US
 * public holiday (and Christmas Eve) is closed unless the company lists it in `working_holiday_days`.
 *
 * A `full_day` entry in `special_days` (`{"date": "2026-12-26", "type": "full_day", "name": "Inventory
 * count"}`) closes that one date whatever the schedule says, a working holiday included. A `half_day`
 * entry carries no hours, so the day keeps its schedule. Like a holiday, a closed date shuts the
 * window that would open on it: a night shift begun the evening before still runs to its end.
 *
 * Past instants are judged against today's settings: the schedule keeps no history.
 */
final class BusinessHours
{
    private ?array $weeklyHours = null;
    private ?array $simpleHours = null;
    private array $workingDays;
    private array $observedHolidays;

    /** @var array<string, string|null> the reason for each closed date, keyed by `Y-m-d` */
    private array $closedDates;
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
        } elseif (isset($hours['opens_at_local']) || isset($hours['closes_at_local'])) {
            $this->simpleHours = $hours;
        }

        $workingDays = $company->get(ConfigurationEnum::WORKING_DAYS->value);
        $this->workingDays = array_values(array_unique(array_filter(array_map(
            fn (mixed $day): string => $this->normalizeDayName((string) $day),
            is_array($workingDays) ? $workingDays : []
        ))));

        $holidays = $company->get(ConfigurationEnum::WORKING_HOLIDAY_DAYS->value);
        $this->observedHolidays = is_array($holidays) ? $holidays : [];

        $specialDays = $company->get(ConfigurationEnum::SPECIAL_DAYS->value);
        $this->closedDates = $this->readClosedDates(is_array($specialDays) ? $specialDays : []);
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
        return $this->openWindowAt($at, $honourHolidays) !== null;
    }

    /**
     * A window that closes at or before it opens ("22:00 - 02:00") runs past midnight, so the
     * previous day's window is asked too. A day's holiday and working-day rules follow the day the
     * window opened.
     *
     * @return array{0: Carbon, 1: Carbon}|null the window `$at` falls in, null when closed
     */
    private function openWindowAt(Carbon $at, bool $honourHolidays = true): ?array
    {
        $local = $this->local($at);

        foreach ([$local, $local->copy()->subDay()] as $day) {
            if (! $this->isOpenDay($day, $honourHolidays)) {
                continue;
            }

            [$opensAt, $closesAt] = $this->openCloseOn($day);

            if ($opensAt !== null && $closesAt !== null && $local->between($opensAt, $closesAt)) {
                return [$opensAt, $closesAt];
            }
        }

        return null;
    }

    /**
     * @return array{0: Carbon|null, 1: Carbon|null} the day's opening and closing, on the company's clock
     */
    public function openCloseOn(Carbon $at): array
    {
        $local = $this->local($at);

        if ($this->simpleHours !== null) {
            return $this->window(
                $local,
                (string) ($this->simpleHours['opens_at_local'] ?? '09:00:00'),
                (string) ($this->simpleHours['closes_at_local'] ?? '21:00:00'),
            );
        }

        if ($this->weeklyHours === null) {
            return [null, null];
        }

        $hours = $this->weeklyHourFor($local->englishDayOfWeek);

        if ($hours === null || trim($hours) === '' || ! str_contains($hours, '-')) {
            return [null, null];
        }

        [$open, $close] = array_map('trim', explode('-', $hours, 2));

        return $this->window($local, $open, $close);
    }

    /**
     * A close at or before the open ("22:00 - 02:00") is on the next date. It is parsed on that
     * date, not shifted a day after parsing: on a spring-forward night 02:00 reads as 03:00, and a
     * shifted 03:00 would keep the next night open an hour late.
     *
     * @return array{0: Carbon|null, 1: Carbon|null}
     */
    private function window(Carbon $local, string $open, string $close): array
    {
        $opensAt = $this->makeTime($local, $open);
        $closesAt = $this->makeTime($local, $close);

        if ($opensAt !== null && $closesAt !== null && $closesAt->lte($opensAt)) {
            $closesAt = $this->makeTime($local->copy()->addDay(), $close);
        }

        return [$opensAt, $closesAt];
    }

    /**
     * `is_observed_holiday` means the company is closed for it.
     *
     * @return array{is_holiday: bool, is_observed_holiday: bool, holiday_name: string|null}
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
            'is_observed_holiday' => $holidayName !== null
                && ! in_array($holidayName, $this->observedHolidays, true),
            'holiday_name' => $holidayName,
        ];
    }

    /**
     * Whether the company closed `$at`'s date in `special_days`. Unlike a holiday it is not skipped
     * by `honourHolidays: false`: the company named the date itself.
     */
    public function isClosedDate(Carbon $at): bool
    {
        return array_key_exists($this->local($at)->format('Y-m-d'), $this->closedDates);
    }

    /**
     * @return array<int, array{date: string, name: string|null}> the closed dates from `$at`'s day on, soonest first
     */
    public function closedDatesFrom(Carbon $at): array
    {
        $today = $this->local($at)->format('Y-m-d');
        $upcoming = [];

        foreach ($this->closedDates as $date => $name) {
            if ($date >= $today) {
                $upcoming[] = ['date' => $date, 'name' => $name];
            }
        }

        return $upcoming;
    }

    /**
     * Why `$at`'s whole day is closed: the name the company gave a closed date, the holiday it does
     * not work, or the schedule leaving the day out. Null on a day the company opens, before
     * opening and after closing included, and for a company with no hours set.
     */
    public function closedAllDayReason(Carbon $at): ?string
    {
        $local = $this->local($at);
        $date = $local->format('Y-m-d');

        if (array_key_exists($date, $this->closedDates)) {
            return $this->closedDates[$date] ?? 'Closed for the day';
        }

        if (! $this->hasSchedule()) {
            return null;
        }

        $holiday = $this->holidayOn($local);

        if ($holiday['is_observed_holiday']) {
            return $holiday['holiday_name'];
        }

        [$opensAt, $closesAt] = $this->openCloseOn($local);

        return $this->isWorkingDay($local) && $opensAt !== null && $closesAt !== null
            ? null
            : 'Not a working day';
    }

    /**
     * The next opening after `$at`, within two weeks; `$at` itself when none is found.
     * `$honourHolidays` false skips no holiday, matching `isOpenAt($at, honourHolidays: false)`.
     */
    public function nextOpenAfter(Carbon $at, bool $honourHolidays = true): Carbon
    {
        $local = $this->local($at);
        [$todayOpen, $todayClose] = $this->openCloseOn($local);

        if ($this->isOpenDay($local, $honourHolidays)
            && $todayOpen !== null
            && $todayClose !== null
            && $local->lt($todayOpen)) {
            return $todayOpen->copy();
        }

        $cursor = $local->copy()->addDay();

        for ($i = 0; $i < 14; $i++) {
            if ($this->isOpenDay($cursor, $honourHolidays)) {
                [$open, $close] = $this->openCloseOn($cursor);

                if ($open !== null && $close !== null) {
                    return $open->copy();
                }
            }

            $cursor->addDay();
        }

        return $local;
    }

    /**
     * Whether `$at`'s day is one the company opens on: a working day it did not close in
     * `special_days`, with hours when it keeps a schedule. A company with no hours set is not read
     * as closed all week. Holidays are left to the caller.
     */
    public function isOpenOn(Carbon $at): bool
    {
        if (! $this->isWorkingDay($this->local($at)) || $this->isClosedDate($at)) {
            return false;
        }

        [$opensAt, $closesAt] = $this->openCloseOn($at);

        return ! $this->hasSchedule() || ($opensAt !== null && $closesAt !== null);
    }

    /**
     * What the work-hours tools tell an agent about `$now`.
     *
     * `after_hours` is also the hour before opening, which agents word as "out for the day":
     * `opens_later_today` and the "today, " in `next_open_human` tell the two apart.
     *
     * `closed_today` is the whole day shut (a closed date, a holiday the company does not work, a
     * day off the schedule) with `closed_reason` saying which. A closed date shows no opening or
     * closing time: the weekday's usual hours next to it read as "open until five".
     *
     * @return array{
     *     status: string,
     *     opens_later_today: bool,
     *     closed_today: bool,
     *     closed_reason: string|null,
     *     weekday: string,
     *     opens_at_local: string,
     *     closes_at_local: string,
     *     next_open_iso: string,
     *     next_open_human: string,
     *     current_time: string
     * }
     */
    public function statusAt(Carbon $now): array
    {
        $local = $this->local($now);
        $openWindow = $this->openWindowAt($local);
        [$opensAt, $closesAt] = $openWindow ?? $this->openCloseOn($local);
        $closedReason = $openWindow === null ? $this->closedAllDayReason($local) : null;

        if ($openWindow === null && $this->isClosedDate($local)) {
            [$opensAt, $closesAt] = [null, null];
        }

        $nextOpen = $this->nextOpenAfter($local);
        $relativeDay = $this->relativeDay($nextOpen, $local);

        return [
            'status' => $openWindow !== null ? 'work_hours' : 'after_hours',
            'opens_later_today' => $openWindow === null && $relativeDay === 'today, ',
            'closed_today' => $closedReason !== null,
            'closed_reason' => $closedReason,
            'weekday' => $local->englishDayOfWeek,
            'opens_at_local' => $opensAt?->format('H:i') ?? '',
            'closes_at_local' => $closesAt?->format('H:i') ?? '',
            'next_open_iso' => $nextOpen->toIso8601String(),
            'next_open_human' => $relativeDay . $nextOpen->format('l jS \\a\\t h:i A'),
            'current_time' => $local->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * nextOpenAfter() hands `$local` back when it finds no opening, and that is not "today".
     */
    private function relativeDay(Carbon $nextOpen, Carbon $local): string
    {
        return match (true) {
            $nextOpen->lte($local) => '',
            $nextOpen->isSameDay($local) => 'today, ',
            $nextOpen->isSameDay($local->copy()->addDay()) => 'tomorrow, ',
            default => '',
        };
    }

    private function isOpenDay(Carbon $local, bool $honourHolidays = true): bool
    {
        return $this->isWorkingDay($local)
            && ! $this->isClosedDate($local)
            && ! ($honourHolidays && $this->holidayOn($local)['is_observed_holiday']);
    }

    /**
     * An entry is read the way BusinessDayCalculator matches the same setting: the exact `full_day`
     * and a `Y-m-d` date. Any other spelling is dropped rather than guessed into a day nobody asked
     * to close.
     *
     * @return array<string, string|null>
     */
    private function readClosedDates(array $specialDays): array
    {
        $closedDates = [];

        foreach ($specialDays as $specialDay) {
            if (! is_array($specialDay) || ($specialDay['type'] ?? null) !== SpecialDayTypeEnum::FULL_DAY->value) {
                continue;
            }

            $date = $specialDay['date'] ?? null;

            if (! is_string($date)
                || preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts) !== 1
                || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                continue;
            }

            $closedDates[$date] = Str::trimToNull(is_string($specialDay['name'] ?? null) ? $specialDay['name'] : null);
        }

        ksort($closedDates);

        return $closedDates;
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
        return ucfirst(strtolower(trim($day)));
    }

    private function looksLikeWeeklyMap(array $hours): bool
    {
        $keys = array_map(fn (mixed $key): string => $this->normalizeDayName((string) $key), array_keys($hours));

        return array_intersect($keys, Carbon::getDays()) !== [];
    }

    /**
     * Settings carry "09:00", "9:00 AM" and "08:00:00" alike; a bare hour ("9") reads as 9:00. A
     * time that cannot be read leaves that day without a window (closed) rather than throwing into
     * the agents' tools.
     */
    private function makeTime(Carbon $local, string $time): ?Carbon
    {
        $time = trim($time);
        $time = match (true) {
            $time === '' => '00:00',
            ctype_digit($time) => $time . ':00',
            default => $time,
        };

        try {
            return Carbon::parse($local->format('Y-m-d') . ' ' . $time, $this->timezone);
        } catch (InvalidFormatException) {
            return null;
        }
    }
}
