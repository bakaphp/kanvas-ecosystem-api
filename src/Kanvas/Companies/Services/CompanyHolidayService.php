<?php

declare(strict_types=1);

namespace Kanvas\Companies\Services;

use Carbon\Carbon;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\BusinessHours;
use Yasumi\Yasumi;

class CompanyHolidayService
{
    /** A company turns this one on itself (`holiday_epiphany`), so it closes for it like a public holiday. */
    private const string EPIPHANY = 'Epiphany';

    public function __construct(
        private readonly Companies $company,
    ) {
    }

    /**
     * Resolve the holiday status for a given date: whether it is a holiday, whether the company is
     * open that day and whether the company recognizes it for the AI to acknowledge
     * (recognized_holiday_days).
     *
     * Agents read `is_a_working_day: false` as "closed today", so it is false only when the company
     * is: on a date it closed in `special_days` (`is_closed_date`, which wins over a working holiday),
     * on a holiday it closes for (BusinessHours' list, plus Epiphany when turned on), or a day the
     * schedule leaves out. The other named days (Halloween, Valentine's Day) follow the schedule.
     *
     * @param Carbon|null $date read as a calendar date, whatever its timezone; today on the company's clock when null
     */
    public function check(?Carbon $date = null): array
    {
        $hours = new BusinessHours($this->company);
        $date = Carbon::parse(($date ?? $hours->local(Carbon::now()))->toDateString(), $hours->timezone());

        $workingHolidays = $this->company->get(ConfigurationEnum::WORKING_HOLIDAY_DAYS->value) ?? [];
        $recognizedHolidays = $this->company->get(ConfigurationEnum::RECOGNIZED_HOLIDAY_DAYS->value) ?? [];

        $holidayName = $this->resolveHolidayName($date);
        $closesForTheHoliday = $hours->holidayOn($date)['is_holiday'] || $holidayName === self::EPIPHANY;
        $isClosedDate = $hours->isClosedDate($date);
        $isWorkingDay = ! $isClosedDate
            && ($this->matches($holidayName, $workingHolidays) || (! $closesForTheHoliday && $hours->isOpenOn($date)));
        $isRecognizedHoliday = $this->matches($holidayName, $recognizedHolidays);

        //@todo this is a temp solution till frontend changes to use is_recognized
        $isHoliday = empty($recognizedHolidays) ? $holidayName !== null : $isRecognizedHoliday;

        return [
            'is_holiday' => $isHoliday,
            'is_a_working_day' => $isWorkingDay,
            'is_recognized_holiday' => $isRecognizedHoliday,
            'is_closed_date' => $isClosedDate,
            'closed_date_reason' => $isClosedDate ? $hours->closedAllDayReason($date) : null,
            'holiday_info' => $isHoliday ? [
                'holiday' => $holidayName,
                'company_observes' => $isWorkingDay,
                'company_recognizes' => $isRecognizedHoliday,
            ] : null,
            'date_checked' => $date->toDateString(),
        ];
    }

    /**
     * Resolve the name of the holiday on the given date, covering both US federal
     * holidays (via Yasumi) and the common non-federal days companies recognize
     * (Mother's/Father's Day, New Year's Eve, etc.) that Yasumi omits.
     */
    private function resolveHolidayName(Carbon $date): ?string
    {
        $usHolidays = Yasumi::create('USA', $date->year);
        foreach ($usHolidays as $holiday) {
            if ($holiday->format('Y-m-d') === $date->format('Y-m-d')) {
                return $holiday->getName();
            }
        }

        foreach ($this->nonFederalHolidays($date->year) as $name => $holidayDate) {
            if ($holidayDate === $date->format('Y-m-d')) {
                return $name;
            }
        }

        if ($this->company->get('holiday_epiphany') && $date->format('m-d') === '01-06') {
            return self::EPIPHANY;
        }

        return null;
    }

    /**
     * Date (Y-m-d) for each non-federal holiday companies commonly recognize.
     */
    private function nonFederalHolidays(int $year): array
    {
        return [
            "Valentine's Day" => Carbon::create($year, 2, 14)->toDateString(),
            "Mother's Day" => Carbon::parse("second sunday of may $year")->toDateString(),
            "Father's Day" => Carbon::parse("third sunday of june $year")->toDateString(),
            'Halloween' => Carbon::create($year, 10, 31)->toDateString(),
            'Christmas Eve' => Carbon::create($year, 12, 24)->toDateString(),
            "New Year's Eve" => Carbon::create($year, 12, 31)->toDateString(),
        ];
    }

    /**
     * Fuzzy-match a resolved holiday name against a free-text config list.
     * Tolerates apostrophes, the trailing word "Day", and singular/plural
     * variants (e.g. "New Year" matches "New Year's Day").
     */
    private function matches(?string $holidayName, array $list): bool
    {
        if ($holidayName === null) {
            return false;
        }

        $target = $this->normalize($holidayName);
        if ($target === '') {
            return false;
        }

        foreach ($list as $candidate) {
            $normalized = $this->normalize((string) $candidate);
            if ($normalized === '') {
                continue;
            }

            if (str_contains($normalized, $target) || str_contains($target, $normalized)) {
                return true;
            }
        }

        return false;
    }

    private function normalize(string $name): string
    {
        $name = strtolower($name);
        $name = str_replace("'", '', $name);
        $name = (string) preg_replace('/[^a-z0-9]+/', ' ', $name);
        $name = (string) preg_replace('/\bday\b/', '', $name);

        return trim((string) preg_replace('/\s+/', ' ', $name));
    }
}
