<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Carbon\Carbon;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\BusinessHours;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;
use Yasumi\Yasumi;

#[AgentTool(name: 'Company Information', category: 'crm', readOnly: true)]
class CompanyInformationTool extends Tool
{
    use HasKanvasContext;

    protected string $name = 'get_company_information';

    protected ?string $description = 'Get the full company profile (name, contact details, address, timezone, language, photo) '
        . 'together with the work schedule: weekly hours, working days, observed holidays, '
        . 'the dates the company closed outside its schedule (closed_dates; on one of them closed_today is true '
        . 'and the whole day is after hours), current open/closed status, next open time, '
        . 'and the holiday calendar for the current year '
        . '(federal holidays + whether the company stays open on each).';

    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'companies_id',
                type: PropertyType::INTEGER,
                description: 'The ID of the company to retrieve information for.',
                required: true,
            ),
        ];
    }

    public function __invoke(int $companies_id): array
    {
        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('company information');
        }

        $refusal = $this->narrowReadScope($companies_id);

        if ($refusal !== null) {
            return $refusal;
        }

        $company = Companies::getById($companies_id);
        $hours = new BusinessHours($company);
        $workSchedule = $hours->statusAt(Carbon::now());
        $observedHolidays = $company->get(ConfigurationEnum::WORKING_HOLIDAY_DAYS->value) ?? [];

        $tz = $company->timezone ?? 'UTC';
        $today = Carbon::today($tz);
        $holidaysCalendar = $this->buildHolidaysCalendar(
            $today,
            $observedHolidays,
            (bool) $company->get('holiday_epiphany')
        );
        // A closed date wins over a holiday the company works.
        $closedDates = array_column($hours->closedDatesFrom($today->copy()->startOfYear()), 'date');
        $holidaysCalendar = array_map(
            fn (array $holiday): array => [
                ...$holiday,
                'company_observes_as_working_day' => $holiday['company_observes_as_working_day']
                    && ! in_array($holiday['date'], $closedDates, true),
            ],
            $holidaysCalendar
        );
        $todayHoliday = $this->getTodayHoliday($today, $holidaysCalendar);

        return [
            'id' => $company->id,
            'uuid' => $company->uuid,
            'name' => $company->name,
            'email' => $company->email,
            'phone' => $company->phone,
            'website' => $company->website,
            'address' => $company->address,
            'address_2' => $company->address_2,
            'city' => $company->city,
            'state' => $company->state,
            'country' => $company->country,
            'zip' => $company->zip,
            'zipcode' => $company->zipcode,
            'country_code' => $company->country_code,
            'timezone' => $company->timezone,
            'language' => $company->language,
            'is_active' => (bool) $company->is_active,
            'photo' => $company->getPhoto()?->url,
            'work_schedule' => [
                'status' => $workSchedule['status'],
                'closed_today' => $workSchedule['closed_today'],
                'closed_reason' => $workSchedule['closed_reason'],
                'weekday' => $workSchedule['weekday'],
                'opens_at_local' => $workSchedule['opens_at_local'],
                'closes_at_local' => $workSchedule['closes_at_local'],
                'next_open_iso' => $workSchedule['next_open_iso'],
                'next_open_human' => $workSchedule['next_open_human'],
                'current_time' => $workSchedule['current_time'],
                'company_timezone' => $hours->timezone(),
                'weekly_hours' => $company->get(ConfigurationEnum::WORKING_HOURS->value) ?? null,
                'working_days' => $company->get(ConfigurationEnum::WORKING_DAYS->value) ?? [],
                'observed_holidays' => $observedHolidays,
                'closed_dates' => $hours->closedDatesFrom(Carbon::now()),
            ],
            'holidays' => [
                'today' => $todayHoliday,
                'calendar' => $holidaysCalendar,
            ],
        ];
    }

    protected function buildHolidaysCalendar(Carbon $reference, array $observedHolidays, bool $observesEpiphany): array
    {
        $usHolidays = Yasumi::create('USA', $reference->year);
        $calendar = [];

        foreach ($usHolidays as $holiday) {
            $name = $holiday->getName();
            $calendar[] = [
                'date' => $holiday->format('Y-m-d'),
                'name' => $name,
                'company_observes_as_working_day' => in_array($name, $observedHolidays, true),
            ];
        }

        $calendar[] = [
            'date' => sprintf('%d-12-24', $reference->year),
            'name' => 'Christmas Eve',
            'company_observes_as_working_day' => in_array('Christmas Eve', $observedHolidays, true),
        ];

        if ($observesEpiphany) {
            $calendar[] = [
                'date' => sprintf('%d-01-06', $reference->year),
                'name' => 'Epiphany',
                'company_observes_as_working_day' => in_array('Epiphany', $observedHolidays, true),
            ];
        }

        usort($calendar, fn (array $a, array $b) => strcmp($a['date'], $b['date']));

        return $calendar;
    }

    protected function getTodayHoliday(Carbon $today, array $calendar): array
    {
        $todayDate = $today->toDateString();

        foreach ($calendar as $entry) {
            if ($entry['date'] === $todayDate) {
                return [
                    'is_holiday' => true,
                    'name' => $entry['name'],
                    'company_open' => $entry['company_observes_as_working_day'],
                    'date' => $todayDate,
                ];
            }
        }

        return [
            'is_holiday' => false,
            'name' => null,
            'company_open' => null,
            'date' => $todayDate,
        ];
    }
}
