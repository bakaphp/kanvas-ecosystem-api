<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\DataTransferObject;

use Baka\Support\Str;
use DateTime;
use Illuminate\Support\Arr;
use Kanvas\ActionEngine\Actions\Enums\ActionEnum;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Support\Phone;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Locations\Models\States;
use Kanvas\Social\Messages\Models\Message;
use Spatie\LaravelData\Data;
use Throwable;

class CreditApp extends Data
{
    public const string HOUSING_TYPE_OWNER = 'Homeowner';

    public function __construct(
        public readonly array $address,
        public readonly array $personalInformation,
        public readonly array $licenseData,
        public readonly ?string $companyName = null,
        public readonly ?string $businessNote = null
    ) {
    }

    public static function fromMessage(Message $message, ?People $people = null): self
    {
        $company = $message->company;
        $message = $message->getMessage();
        $formData = $message['data']['form'];
        $companyName = null;
        $businessNote = null;

        if (($message['verb'] ?? '') === ActionEnum::BUSINESS_CREDIT_APP->value) {
            $businessName = $formData['personal']['business_name'] ?? null;
            $companyName = is_scalar($businessName) ? Str::trimToNull((string) $businessName) : null;
            $businessNote = static::businessNote($formData);
            $formData = static::businessFormAsCreditApp($formData);
        }

        $durationAtAddress = explode('.', $formData['housing']['time_at_address'] ?? '');
        $durationAtJob = explode('.', $formData['financial']['years_at_current_employment'] ?? '');
        $durationAtPreviousJob = explode('.', $formData['financial']['years_at_previous_employment'] ?? '');

        try {
            $contactDOB = isset($formData['personal']['dob']) && ! empty($formData['personal']['dob']) ? new DateTime($formData['personal']['dob']) : null;
        } catch (Throwable $e) {
            $contactDOB = null;
        }

        $previousEmployerStateId = $formData['financial']['previous_state']['id'] ?? 0;
        $previousEmployersState = $previousEmployerStateId > 0 ? States::find($previousEmployerStateId) : null;
        $currentEmployerStateId = $formData['financial']['state']['id'] ?? 0;
        $currentEmployerState = $currentEmployerStateId > 0 ? States::find($currentEmployerStateId) : null;
        $currentEmployerPhoneNumber = Phone::removeUSCountryCode($formData['financial']['current_employer_phone'] ?? '');
        $currentEmployerPhoneNumber = strlen($currentEmployerPhoneNumber) === 10 ? $currentEmployerPhoneNumber : '';
        $previousEmployerPhoneNumber = Phone::removeUSCountryCode($formData['financial']['previous_employer_phone'] ?? '');
        $previousEmployerPhoneNumber = strlen($previousEmployerPhoneNumber) === 10 ? $previousEmployerPhoneNumber : '';
        $defaultState = $company->get(ConfigurationEnum::DEFAULT_STATE_KEY->value) ?? 'FL';

        $result = [
            'address' => [
                [
                    'AddressId' => 0,
                    'AddressType' => 'Primary',
                    'StreetAddress' => $formData['housing']['address'] ?? '',
                    'StreetAddress2' => $formData['housing']['address_line2'] ?? '',
                    'City' => $formData['housing']['city']['name'] ?? ($formData['housing']['city'] ?? ''),
                    'State' => $formData['housing']['state']['code'] ?? '',
                    'PostalCode' => ! empty($formData['housing']['zip_code']) ? Str::digitsOnly((string) $formData['housing']['zip_code']) : '',
                    'Duration' => isset($formData['housing']['time_at_address']) && ! empty($formData['housing']['time_at_address']) ? (string) $formData['housing']['time_at_address'] : '0',
                ],
            ],
            'personalInformation' => [
                'ContactId' => 0,
                'Ssn' => $formData['personal']['ssn'] ?? '',
                'PersonalDates' => $contactDOB instanceof DateTime
                    ? [['DateType' => 'DateOfBirth', 'DateValue' => $contactDOB->format('Y-m-d\TH:i:s\Z')]]
                    : [],
                'HousingInformation' => [
                    'HousingType' => static::homeTypeMapper($formData['housing']['residence_type'] ?? ''),
                    'DurationYears' => (int) ($durationAtAddress[0] ?? 0),
                    'DurationMonths' => isset($durationAtAddress[1]) ? (int) $durationAtAddress[1] : 0,
                    'Expense' => (float) ($formData['housing']['rent'] ?? 0),
                ],
                'CurrentEmploymentInformation' => [
                    'JobTitle' => $formData['financial']['current_employment_title'] ?? '',
                    'EmploymentStatusType' => static::employerStatusMapper($formData['financial']['employment_status'] ?? ''),
                    'DurationYears' => (int) ($durationAtJob[0] ?? 0),
                    'DurationMonths' => isset($durationAtJob[1]) ? (int) $durationAtJob[1] : 0,
                    'EmployerName' => $formData['financial']['current_employer'] ?? '',
                    'IncomeType' => static::incomeTypeMapper($formData['financial']['income_interval'] ?? ''),
                    'Income' => (float) ($formData['financial']['gross_income'] ?? 0),
                    'EmployerContactPhone' => $currentEmployerPhoneNumber ?? '',
                    'EmployerAddress' => [
                        'StreetAddress' => $formData['financial']['current_employer_address_line1'] ?? '',
                        'StreetAddress2' => $formData['financial']['current_employer_address_line2'] ?? '',
                        'City' => $formData['financial']['city'] ?? '',
                        'State' => $currentEmployerState?->code ?? $defaultState,
                        'PostalCode' => ! empty($formData['financial']['zip_code']) ? Str::digitsOnly((string) $formData['financial']['zip_code']) : '',
                    ],
                ],
                'PreviousEmploymentInformation' => [
                    'EmployerName' => $formData['financial']['previous_employer'] ?? '',
                    'DurationYears' => (int) ($durationAtPreviousJob[0] ?? 0),
                    'DurationMonths' => isset($durationAtPreviousJob[1]) ? (int) $durationAtPreviousJob[1] : 0,
                    'EmployerContactPhone' => $previousEmployerPhoneNumber ?? '',
                    'EmployerAddress' => [
                        'StreetAddress' => $formData['financial']['previous_employer_address_line1'] ?? '',
                        'StreetAddress2' => $formData['financial']['previous_employer_address_line2'] ?? '',
                        'City' => $formData['financial']['previous_city']['name'] ?? '',
                        'State' => $previousEmployerStateId > 0 ? ($previousEmployersState?->code ?? $defaultState) : '',
                        'PostalCode' => ! empty($formData['financial']['previous_zip_code']) ? Str::digitsOnly((string) $formData['financial']['previous_zip_code']) : '',
                    ],
                ],
                'BankInformation' => [
                    'OtherMonthlyIncome' => (float) ($formData['financial']['other_income'] ?? 0),
                    'OtherMonthlyIncomeSource' => ! empty($formData['financial']['other_income_source']) ? substr($formData['financial']['other_income_source'], 0, 50) : '',
                ],
            ],
            'licenseData' => [],
        ];

        if ($contactDOB instanceof DateTime) {
            $result['licenseData']['DateOfBirth'] = $contactDOB->format('Y-m-d\TH:i:s\Z');
        }

        if (isset($formData['personal']['drivers_license']) && isset($formData['personal']['drivers_license_state'])) {
            $result['licenseData']['LicenseID'] = $formData['personal']['drivers_license'];
            $result['licenseData']['Country'] = 'US';
            $result['licenseData']['State'] = isset($formData['personal']['drivers_license_state']['code']) ? $formData['personal']['drivers_license_state']['code'] : $formData['personal']['drivers_license_state'];
        } elseif ($peopleLicense = $people?->getDriverLicense()) {
            $result['licenseData']['LicenseID'] = $peopleLicense->number;
            $result['licenseData']['Country'] = 'US';
            $result['licenseData']['State'] = $peopleLicense->state;

            if (! isset($result['licenseData']['DateOfBirth']) && $peopleLicense->dob !== null) {
                $result['licenseData']['DateOfBirth'] = $peopleLicense->dob->format('Y-m-d\TH:i:s\Z');
            }
        }

        //set state
        if (isset($formData['housing']['state']['id']) && $formData['housing']['state']['id'] > 0 && empty($result['licenseData']['State'])) {
            $housingState = States::find($formData['housing']['state']['id']);
            $result['licenseData']['State'] = $housingState?->code ?? $defaultState;
        }

        if (isset($formData['housing']['previous_address']) && ! empty($formData['housing']['previous_address'])) {
            $result['address'][1]['AddressId'] = 1;
            $result['address'][1]['AddressType'] = 'Previous';
            $result['address'][1]['StreetAddress'] = $formData['housing']['previous_address'] ?? '';
            $result['address'][1]['StreetAddress2'] = $formData['housing']['previous_address_line2'] ?? '';
            $result['address'][1]['State'] = $formData['housing']['previous_state']['code'] ?? '';
            $result['address'][1]['City'] = $formData['housing']['previous_city']['name'] ?? ($formData['housing']['previous_city'] ?? '');
            $result['address'][1]['PostalCode'] = $formData['housing']['previous_zip_code'] ?? '';
            $result['address'][1]['Duration'] = isset($formData['housing']['previous_time_at_address']) && ! empty($formData['housing']['previous_time_at_address']) ? (string) $formData['housing']['previous_time_at_address'] : '0';
        }

        foreach (['county', 'previous_county'] as $index => $key) {
            $county = $formData['housing'][$key] ?? null;
            $county = is_string($county) ? Str::trimToNull($county) : null;
            if (isset($result['address'][$index]) && $county !== null) {
                $result['address'][$index]['County'] = $county;
            }
        }

        return new self(
            address: $result['address'],
            personalInformation: $result['personalInformation'],
            licenseData: $result['licenseData'],
            companyName: $companyName,
            businessNote: $businessNote
        );
    }

    /**
     * The business form flattens the officer under `cojoint`. Their previous_* keys are a home
     * address; left in `financial` they would be read as a previous employer's.
     */
    protected static function businessFormAsCreditApp(array $formData): array
    {
        $officer = $formData['cojoint'] ?? [];
        $financial = [
            ...Arr::except($officer, ['previous_state', 'previous_city', 'previous_zip_code']),
            'current_employer_address_line1' => $officer['current_employment_address'] ?? '',
            'city' => $officer['current_employment_city'] ?? '',
            'state' => $officer['current_employment_state'] ?? null,
            'zip_code' => $officer['current_employment_zip_code'] ?? '',
        ];

        // Dealer forms that ask the officer for no income of their own still ask for the business's,
        // and that figure is annual (the PDF prints it as gross annual income).
        $businessIncome = $formData['personal']['gross_income'] ?? null;
        if ((float) ($officer['gross_income'] ?? 0) <= 0 && (float) ($businessIncome ?? 0) > 0) {
            $financial['gross_income'] = $businessIncome;
            $financial['income_interval'] = 'yearly';
        }

        return [
            'personal' => $officer,
            'housing' => $officer,
            'financial' => $financial,
        ];
    }

    /**
     * The business and its bank have no field on a VinSolutions contact, so they travel as a lead
     * note. The account number is left out on purpose: a note is readable by the whole dealership.
     */
    protected static function businessNote(array $formData): ?string
    {
        $business = $formData['personal'] ?? [];
        $bank = $formData['bank'] ?? [];

        $lines = array_filter([
            'Business' => $business['business_name'] ?? null,
            'Contact' => trim(($business['first_name'] ?? '') . ' ' . ($business['last_name'] ?? '')),
            'Title' => $business['title'] ?? null,
            'Open date' => $business['open_date'] ?? null,
            'Business phone' => ($business['phone'] ?? null) ?: ($business['business_phone_number'] ?? null),
            'Gross annual income' => $business['gross_income'] ?? null,
            'Bank' => $bank['name'] ?? null,
            'Account type' => $bank['account_type'] ?? null,
            'Bank officer' => $bank['officer_contact_name'] ?? null,
            'Bank phone' => $bank['phone_number'] ?? null,
        ], fn ($value): bool => is_scalar($value) && Str::trimToNull((string) $value) !== null);

        if ($lines === []) {
            return null;
        }

        $note = 'Business Credit App details';
        foreach ($lines as $label => $value) {
            $note .= "\n" . $label . ': ' . trim((string) $value);
        }

        return $note;
    }

    /**
    * Get the employ status from vin solution.
    */
    protected static function employerStatusMapper(string $status): string
    {
        return match (strtolower(trim($status))) {
            'part time', 'full time', 'seasonal', 'temporary', 'employed',
            'self employed', 'self-employed', 'contract', 'contractor' => 'Employed',
            'not applicable' => 'Unemployed',
            'unemployed' => 'Unemployed',
            'military', 'active military' => 'Active Military',
            'retired' => 'Retired',
            default => 'Other',
        };
    }

    protected static function homeTypeMapper(string $type): string
    {
        return match (strtolower(trim($type))) {
            'own', 'mortgage', 'own free & clear' => self::HOUSING_TYPE_OWNER,
            'rent', 'renting' => 'Rent',
            'relative', 'with relatives' => 'Family',
            default => 'Other',
        };
    }

    /**
     * Map income type to vin solutions values.
     */
    protected static function incomeTypeMapper(string $type): string
    {
        switch (strtolower(trim($type))) {
            case 'weekly':
                return 'Weekly';
            case 'bi-weekly':
                return 'BiWeekly';
            case 'monthly':
                return 'Monthly';
            case 'yearly':
                return 'Annual';
            default:
                return 'Monthly';
        }
    }
}
