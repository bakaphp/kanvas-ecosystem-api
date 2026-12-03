<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Credit700\DataTransferObject;

use Baka\Support\DateHelper;
use Baka\Support\Money;
use Baka\Support\Str;
use Baka\Traits\ScalarCoercionTrait;
use Kanvas\Guild\Customers\DataTransferObject\Address as AddressData;
use Kanvas\Guild\Customers\Models\People;
use Spatie\LaravelData\Data;

class CreditApplication extends Data
{
    use ScalarCoercionTrait;

    public function __construct(
        public readonly string $name,
        public readonly string $ssn,
        public readonly string $address,
        public readonly string $city,
        public readonly string $state,
        public readonly string $zip,
        public readonly ?string $dob = null,
        public readonly ?string $email = null,
        public readonly ?string $phone = null,
        public readonly ?string $mobileNumber = null,
        public readonly ?string $employer = null,
        public readonly ?string $employmentStatus = null,
        public readonly ?string $position = null,
        public readonly ?int $employmentYears = null,
        public readonly ?int $employmentMonths = null,
        public readonly ?string $workPhone = null,
        public readonly ?string $previousEmployer = null,
        public readonly ?int $previousEmploymentYears = null,
        public readonly ?string $previousEmploymentTitle = null,
        public readonly ?string $previousWorkPhone = null,
        public readonly ?float $monthlyIncome = null,
        public readonly ?float $otherIncome = null,
        public readonly ?string $otherIncomeExplanation = null,
        public readonly ?string $housingType = null,
        public readonly ?float $housingPayment = null,
        public readonly ?string $driversLicenseNumber = null,
        public readonly ?string $driversLicenseState = null,
        public readonly ?int $currentAddressPeriod = null,
        public readonly ?string $previousAddress = null,
        public readonly ?string $previousCity = null,
        public readonly ?string $previousState = null,
        public readonly ?string $previousZip = null,
        public readonly ?int $previousAddressPeriod = null,
        public readonly ?string $comments = null,
    ) {
    }

    /**
     * Build from the submitted credit-app form data. The business credit app has no `housing` or
     * `financial` section: the officer, the company and its legal address all sit under `personal`,
     * so each business field is the fallback for the consumer field it stands in for.
     *
     * @param array<string, mixed> $formData the `message['data']['form']` array
     */
    public static function fromMultiple(array $formData, People $people): self
    {
        $personal = $formData['personal'] ?? [];
        $housing = $formData['housing'] ?? $personal;
        $financial = $formData['financial'] ?? [];

        $employmentDuration = DateHelper::parseDuration(
            $financial['years_at_current_employment'] ?? $personal['years_in_business'] ?? ''
        );

        $peopleLicense = $people->getDriverLicense();
        $hasPreviousAddress = ! empty($housing['previous_address'] ?? null);

        $name = trim(
            ($personal['first_name'] ?? $personal['business_officer_first_name'] ?? '') . ' '
            . ($personal['last_name'] ?? $personal['business_officer_last_name'] ?? '')
        );

        return new self(
            name: $name !== '' ? $name : $people->getName(),
            ssn: self::ssnOrBusinessTaxId($personal),
            address: self::normalizeStreet($housing['address'] ?? ''),
            city: self::normalizeCity($housing['city'] ?? null),
            state: self::normalizeState($housing['state'] ?? null),
            zip: self::normalizeZip($housing['zip_code'] ?? ''),
            dob: self::normalizeDob($personal['dob'] ?? null),
            email: self::nullableString($personal['email'] ?? $personal['business_email'] ?? null),
            phone: self::nullableString($personal['home_number'] ?? $personal['business_phone_number'] ?? null),
            mobileNumber: self::nullableString($personal['mobile_number'] ?? null),
            employer: self::nullableString($financial['current_employer'] ?? $personal['business_name'] ?? null),
            employmentStatus: self::normalizeEmploymentStatus($financial['employment_status'] ?? null),
            position: self::nullableString($financial['current_employment_title'] ?? null),
            employmentYears: $employmentDuration['years'],
            employmentMonths: $employmentDuration['months'],
            workPhone: self::nullableString(
                $financial['current_employer_phone'] ?? $personal['business_phone_number'] ?? null
            ),
            previousEmployer: self::nullableString($financial['previous_employer'] ?? null),
            previousEmploymentYears: self::normalizeYears($financial['years_at_previous_employment'] ?? null),
            previousEmploymentTitle: self::nullableString($financial['previous_employment_title'] ?? null),
            previousWorkPhone: self::nullableString($financial['previous_employer_phone'] ?? null),
            monthlyIncome: self::normalizeMonthlyIncome(
                $financial['gross_income'] ?? null,
                $financial['income_interval'] ?? null
            ),
            otherIncome: self::nullableFloat($financial['other_income'] ?? null),
            otherIncomeExplanation: self::plainText($financial['other_income_source'] ?? null),
            housingType: self::normalizeHousing($housing['residence_type'] ?? null),
            housingPayment: self::nullableFloat($housing['rent'] ?? null),
            driversLicenseNumber: self::nullableString($personal['drivers_license'] ?? null)
                ?? $peopleLicense?->number,
            driversLicenseState: self::normalizeState($personal['drivers_license_state'] ?? null)
                ?: $peopleLicense?->state,
            currentAddressPeriod: self::normalizeYears($housing['time_at_address'] ?? null),
            previousAddress: $hasPreviousAddress ? self::normalizeStreet($housing['previous_address']) : null,
            previousCity: $hasPreviousAddress ? self::normalizeCity($housing['previous_city'] ?? null) : null,
            previousState: $hasPreviousAddress ? self::normalizeState($housing['previous_state'] ?? null) : null,
            previousZip: $hasPreviousAddress ? self::normalizeZip($housing['previous_zip_code'] ?? '') : null,
            previousAddressPeriod: $hasPreviousAddress
                ? self::normalizeYears($housing['previous_time_at_address'] ?? null)
                : null,
            comments: self::buildComments($personal, $housing, $financial),
        );
    }

    private static function ssnOrBusinessTaxId(array $personal): string
    {
        if (self::sendsBusinessTaxIdAsSsn($personal)) {
            return trim((string) $personal['tax_id']);
        }

        return trim((string) ($personal['ssn'] ?? ''));
    }

    /**
     * A business credit app collects the company's tax id and no SSN. RouteOne requires an SSN and
     * the 700Credit spec (6.90) has no tax id field, so the tax id is sent as the SSN and COMMENTS
     * tells the dealer, otherwise RouteOne would hold the company's EIN as the officer's SSN unflagged.
     */
    private static function sendsBusinessTaxIdAsSsn(array $personal): bool
    {
        return ! isset($personal['ssn']) && filled($personal['tax_id'] ?? null);
    }

    /**
     * HOUSING is a case-sensitive enum (spec 6.90: Rent/Own/OwnFreeAndClear/Other) and
     * anything else is dropped, so the form's free labels ("Mortgage", "With Relatives")
     * have to be folded into it. The original label still reaches the dealer via COMMENTS.
     */
    private static function normalizeHousing(?string $residenceType): ?string
    {
        $type = Str::lowerTrim($residenceType);

        return match (true) {
            $type === '' => null,
            str_contains($type, 'free and clear'),
            str_contains($type, 'ownfreeandclear'),
            str_contains($type, 'paid off') => 'OwnFreeAndClear',
            str_contains($type, 'rent') => 'Rent',
            str_contains($type, 'own'), str_contains($type, 'mortgage') => 'Own',
            default => 'Other',
        };
    }

    /**
     * Same case-sensitive enum rule as HOUSING: Employed/Unemployed/SelfEmployed/Retired/Other.
     */
    private static function normalizeEmploymentStatus(?string $status): ?string
    {
        $status = Str::lowerTrim($status);
        $employed = ['employed', 'full time', 'part time', 'contract', 'seasonal', 'temporary', 'military'];

        return match (true) {
            $status === '' => null,
            str_contains($status, 'self'), $status === 'freelancer' => 'SelfEmployed',
            str_contains($status, 'unemployed'), $status === 'not applicable' => 'Unemployed',
            str_contains($status, 'retired') => 'Retired',
            in_array($status, $employed, true) => 'Employed',
            default => 'Other',
        };
    }

    /**
     * RouteOne does not receive HOUSINGPAY or EMPLOYMENTSTATUS (spec 6.90, the R column is
     * blank for both), and HOUSING loses the form's wording once folded into the enum, so the
     * dealer would otherwise never see them. COMMENTS is the one free-text field RouteOne takes.
     * The spec has no business fields at all, so a business app's company details ride here too,
     * including the warning that SSN holds the company's tax id; capped at the spec's 255.
     */
    private static function buildComments(array $personal, array $housing, array $financial): ?string
    {
        $residence = self::plainText($housing['residence_type'] ?? null);
        $rent = self::nullableFloat($housing['rent'] ?? null);
        $status = self::plainText($financial['employment_status'] ?? null);
        $businessName = self::plainText($personal['business_name'] ?? null);
        $dba = self::plainText($personal['dba'] ?? null);
        $businessType = self::plainText($personal['business_type'] ?? null);
        $yearsInBusiness = self::normalizeYears($personal['years_in_business'] ?? null);
        $monthlyProfit = self::nullableFloat($personal['gross_monthly_profit'] ?? null);

        $parts = array_filter([
            $businessName !== null ? 'Business Credit App: ' . $businessName : null,
            $dba !== null ? 'DBA: ' . $dba : null,
            $businessType !== null ? 'Business Type: ' . $businessType : null,
            $yearsInBusiness !== null ? 'Years in Business: ' . $yearsInBusiness : null,
            $monthlyProfit !== null ? 'Gross Monthly Profit: $' . Money::format($monthlyProfit) : null,
            self::sendsBusinessTaxIdAsSsn($personal) ? 'SSN field holds the business Tax ID' : null,
            $residence !== null ? 'Housing: ' . $residence : null,
            $rent !== null ? 'Housing Payment: $' . round($rent) . ' per month' : null,
            $status !== null ? 'Employment Status: ' . $status : null,
        ]);

        return $parts === [] ? null : mb_substr(implode('. ', $parts), 0, 255);
    }

    /**
     * The spec rejects extended characters and most punctuation in free-text fields, and the
     * form passes through whatever the customer typed (curly apostrophes, parentheses).
     */
    private static function plainText(mixed $value): ?string
    {
        return Str::trimToNull(Str::squish(Str::cleanup(Str::ascii((string) $value))));
    }

    /**
     * CURRENTADDRESSPERIOD / PREVADDRESSPERIOD / PREVEMPLOYMENTYEARS are single integer
     * "years" fields in the 700Credit spec with no months counterpart, so the form's
     * "years.months" value rounds to whole years. RouteOne reads anything else as months.
     */
    private static function normalizeYears(mixed $duration): ?int
    {
        if (empty($duration)) {
            return null;
        }

        $parsed = DateHelper::parseDuration($duration);

        return (int) round($parsed['years'] + ($parsed['months'] / 12));
    }

    /**
     * MINCOME is monthly and RouteOne has no income-frequency field, so the form's
     * gross_income has to be converted here from whatever interval the customer picked.
     * Whole dollars: the spec caps the value at 7 characters, which cents blow past
     * for anything over $9,999.99 a month.
     */
    private static function normalizeMonthlyIncome(mixed $income, ?string $interval): ?float
    {
        $income = self::nullableFloat($income);

        if ($income === null) {
            return null;
        }

        $monthly = match (strtolower(trim((string) $interval))) {
            'yearly', 'annually', 'annual' => $income / 12,
            'bi-weekly', 'biweekly' => $income * 26 / 12,
            'weekly' => $income * 52 / 12,
            default => $income,
        };

        return round($monthly);
    }

    /**
     * 700Credit expects the DOB as MM/DD/YYYY. The form submits free-form values
     * (e.g. "14-April-1965"), so parse leniently and reformat; null on unparseable.
     */
    private static function normalizeDob(mixed $dob): ?string
    {
        return DateHelper::tryParseCarbon(self::nullableString($dob))?->format('m/d/Y');
    }

    private static function normalizeCity(array|string|null $city): string
    {
        if (is_array($city)) {
            return (string) ($city['name'] ?? '');
        }

        return (string) ($city ?? '');
    }

    private static function normalizeState(array|string|null $state): string
    {
        if (is_array($state)) {
            return (string) ($state['code'] ?? '');
        }

        return strtoupper((string) ($state ?? ''));
    }

    private static function normalizeZip(mixed $zip): string
    {
        return (string) preg_replace('/[^0-9\-]/', '', (string) $zip);
    }

    private static function normalizeStreet(mixed $street): string
    {
        return AddressData::flattenStreet($street);
    }
}
