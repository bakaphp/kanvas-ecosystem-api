<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Support;

use Baka\Support\Str;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Kanvas\Connectors\VinSolution\DataTransferObject\CreditApp;
use Kanvas\Locations\Models\Countries;
use Kanvas\Locations\Models\States;
use Throwable;

/**
 * A credit app as fields of VinSolutions' customer page. What the customer left empty is left out, so
 * what the dealer already had stays.
 *
 * Dropdowns, numbers and dates are saved from a second hidden field that the page's scripts fill in. Sent
 * without it they are ignored, with no error.
 */
class CustomerFormFields
{
    public const string PREFIX = 'ctl00$ContentPlaceHolder1$';

    private const array HOUSING = ['Homeowner' => 'O', 'Rent' => 'R', 'Family' => 'F'];
    private const array EMPLOYMENT = [
        'Employed' => ['E', 'Employed'],
        'Unemployed' => ['U', 'Unemployed'],
        'Active Military' => ['M', 'Military'],
        'Retired' => ['R', 'Retired'],
    ];
    private const array INCOME = ['Annual' => 'A', 'BiWeekly' => 'BW', 'Monthly' => 'M', 'Weekly' => 'W'];

    /** @var array<string, string> */
    private array $fields = [];

    /**
     * @return array<string, string>
     */
    public static function fromCreditApp(CreditApp $creditApp): array
    {
        $form = new self();
        $personal = $creditApp->personalInformation;

        $form->addresses($creditApp->address);
        $form->identity($personal, $creditApp->licenseData);
        $form->housing($personal['HousingInformation'] ?? []);
        $form->employment($personal['CurrentEmploymentInformation'] ?? []);
        $form->previousEmployment($personal['PreviousEmploymentInformation'] ?? []);

        $form->number('m_OtherMonthlyIncome', $personal['BankInformation']['OtherMonthlyIncome'] ?? 0);
        $form->text('m_OtherMonthlyIncomeSource', $personal['BankInformation']['OtherMonthlyIncomeSource'] ?? '');

        return $form->fields;
    }

    private function addresses(array $addresses): void
    {
        $current = $addresses[0] ?? [];
        $previous = $addresses[1] ?? [];

        $this->address('m_', $current);

        if ($this->address('m_Previous', $previous)) {
            $duration = explode('.', (string) ($previous['Duration'] ?? ''));

            $this->duration('m_PreviousHousingDuration', (int) $duration[0], (int) ($duration[1] ?? 0));
        }
    }

    /**
     * Whole or not at all: a new street beside the city the page already had would be neither address.
     */
    private function address(string $prefix, array $address): bool
    {
        $before = $this->fields;

        $this->text($prefix . 'Address', $address['StreetAddress'] ?? '');
        $this->text($prefix . 'City', $address['City'] ?? '');
        $this->state($prefix . 'State', $address['State'] ?? '');
        $this->text($prefix . 'Zipcode', $address['PostalCode'] ?? '');

        foreach (['Address', 'City', 'State', 'Zipcode'] as $part) {
            if (! isset($this->fields[self::PREFIX . $prefix . $part])) {
                $this->fields = $before;

                return false;
            }
        }

        $this->text($prefix . 'Address', $this->street($address));

        return true;
    }

    private function identity(array $personal, array $license): void
    {
        $ssn = Str::digitsOnly((string) ($personal['Ssn'] ?? ''));

        // The page refuses these, and one bad number would hold back the rest of the credit app.
        if (preg_match('/^(?!000|666)\d{3}(?!00)\d{2}(?!0000)\d{4}$/', $ssn) === 1) {
            $this->text('m_SSN', substr($ssn, 0, 3) . '-' . substr($ssn, 3, 2) . '-' . substr($ssn, 5));
        }

        $this->date('m_BirthDay', $license['DateOfBirth'] ?? $personal['PersonalDates'][0]['DateValue'] ?? null);

        // The state alone is only a guess from the home address.
        if (! empty($license['LicenseID'])) {
            $this->text('m_DLNumber', $license['LicenseID']);
            $this->state('m_DLState', $license['State'] ?? '');
        }
    }

    private function housing(array $housing): void
    {
        $type = $housing['HousingType'] ?? '';

        if (isset(self::HOUSING[$type])) {
            $this->choice('m_CurrentHousingType', self::HOUSING[$type], $type);
        }

        $this->number('m_CurrentHousingExpense', $housing['Expense'] ?? 0);
        $this->duration(
            'm_CurrentHousingDuration',
            (int) ($housing['DurationYears'] ?? 0),
            (int) ($housing['DurationMonths'] ?? 0)
        );
    }

    private function employment(array $job): void
    {
        $address = $job['EmployerAddress'] ?? [];
        $income = $job['IncomeType'] ?? '';

        if (isset(self::EMPLOYMENT[$job['EmploymentStatusType'] ?? ''])) {
            $this->choice('m_EmploymentStatus', ...self::EMPLOYMENT[$job['EmploymentStatusType']]);
        }

        $this->text('m_EmployerName', $job['EmployerName'] ?? '');
        $this->text('m_CurrentEmployerTitle', $job['JobTitle'] ?? '');
        $this->text('m_EmployerContactPhone$PhoneTextBox', $job['EmployerContactPhone'] ?? '');
        $this->duration(
            'm_CurrentEmployerDuration',
            (int) ($job['DurationYears'] ?? 0),
            (int) ($job['DurationMonths'] ?? 0)
        );

        if ((float) ($job['Income'] ?? 0) > 0) {
            $this->number('m_CurrentSalary', $job['Income']);

            if (isset(self::INCOME[$income])) {
                $this->choice('m_CurrentSalaryType', self::INCOME[$income], $income);
            }
        }

        // With no address the state is only the company's default.
        if (! empty($address['StreetAddress']) || ! empty($address['City'])) {
            $this->text('m_EmployerAddress', $this->street($address));
            $this->text('m_EmployerCity', $address['City'] ?? '');
            $this->state('m_EmployerState', $address['State'] ?? '');
            $this->text('m_EmployerZipcode', $address['PostalCode'] ?? '');
        }
    }

    private function previousEmployment(array $job): void
    {
        $this->text('m_PreviousEmployer', $job['EmployerName'] ?? '');
        $this->text('m_PreviousEmployerContactPhone$PhoneTextBox', $job['EmployerContactPhone'] ?? '');
        $this->duration(
            'm_PreviousEmploymentDuration',
            (int) ($job['DurationYears'] ?? 0),
            (int) ($job['DurationMonths'] ?? 0)
        );
    }

    private function street(array $address): string
    {
        return trim(($address['StreetAddress'] ?? '') . ' ' . ($address['StreetAddress2'] ?? ''));
    }

    private function text(string $field, mixed $value): void
    {
        $value = is_scalar($value) ? Str::trimToNull((string) $value) : null;

        if ($value !== null) {
            $this->fields[self::PREFIX . $field] = $value;
        }
    }

    private function duration(string $field, int $years, int $months): void
    {
        if ($years + $months <= 0) {
            return;
        }

        $this->number($field . 'Years', $years, zeroCounts: true);
        $this->number($field . 'Months', min($months, 11), zeroCounts: true);
    }

    private function number(string $field, mixed $value, bool $zeroCounts = false): void
    {
        if ((float) $value <= 0 && ! $zeroCounts) {
            return;
        }

        $value = (string) (float) $value;
        $this->text($field, $value);
        $this->clientState($field, [
            'enabled' => true,
            'emptyMessage' => '',
            'validationText' => $value,
            'valueAsString' => $value,
            'minValue' => 0,
            'maxValue' => 70368744177664,
            'lastSetTextBoxValue' => $value,
        ]);
    }

    private function choice(string $field, string $value, string $text): void
    {
        $this->text($field, $text);
        $this->clientState($field, [
            'logEntries' => [],
            'value' => $value,
            'text' => $text,
            'enabled' => true,
            'checkedIndices' => [],
            'checkedItemsTextOverflows' => false,
        ]);
    }

    private function state(string $field, mixed $code): void
    {
        $code = is_scalar($code) ? strtoupper(trim((string) $code)) : '';
        $name = $code === '' ? null : States::query()
            ->where('countries_id', Countries::getByCode('US')->id)
            ->where('code', $code)
            ->value('name');

        if ($name !== null) {
            $this->choice($field, $code, $name);
        }
    }

    private function date(string $field, mixed $value): void
    {
        try {
            $date = $value instanceof DateTimeInterface || ! empty($value) ? Carbon::parse($value) : null;
        } catch (Throwable) {
            $date = null;
        }

        if ($date === null) {
            return;
        }

        $stamp = $date->format('Y-m-d') . '-00-00-00';
        $this->text($field, $date->format('Y-m-d'));
        $this->text($field . '$dateInput', $date->format('n/j/Y'));
        $this->clientState($field . '_dateInput', [
            'enabled' => true,
            'emptyMessage' => '',
            'validationText' => $stamp,
            'valueAsString' => $stamp,
            'minDateStr' => '1800-01-01-00-00-00',
            'maxDateStr' => '2099-12-31-00-00-00',
            'lastSetTextBoxValue' => $date->format('n/j/Y'),
        ]);
    }

    private function clientState(string $field, array $state): void
    {
        $this->fields[str_replace('$', '_', self::PREFIX . $field) . '_ClientState'] = (string) json_encode($state);
    }
}
