<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\DataTransferObject\CreditApp;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Social\Messages\Models\Message;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CreditAppTest extends TestCase
{
    public function testFullCreditAppShapeMatchesPayload(): void
    {
        $company = Companies::first();
        // pin the default state so the test is independent of company-level config drift
        $company->set(ConfigurationEnum::DEFAULT_STATE_KEY->value, 'FL');

        $message = $this->buildMessageFromPayload($this->basePayload(), $company);

        $creditApp = CreditApp::fromMessage($message);

        $this->assertSame(
            [
                [
                    'AddressId' => 0,
                    'AddressType' => 'Primary',
                    'StreetAddress' => '123 Test St',
                    'StreetAddress2' => '',
                    'City' => 'Testville',
                    'State' => 'IL',
                    'PostalCode' => '60002',
                    'Duration' => '21.0',
                ],
            ],
            $creditApp->address
        );

        $this->assertSame(
            [
                'ContactId' => 0,
                'Ssn' => '000000000',
                'PersonalDates' => [
                    ['DateType' => 'DateOfBirth', 'DateValue' => '1978-04-08T00:00:00Z'],
                ],
                'HousingInformation' => [
                    'HousingType' => 'Homeowner',
                    'DurationYears' => 21,
                    'DurationMonths' => 0,
                    'Expense' => 2600.0,
                ],
                'CurrentEmploymentInformation' => [
                    'JobTitle' => 'QA Engineer',
                    'EmploymentStatusType' => 'Employed',
                    'DurationYears' => 28,
                    'DurationMonths' => 0,
                    'EmployerName' => 'Acme Test Corp',
                    'IncomeType' => 'Monthly',
                    'Income' => 97500.0,
                    'EmployerContactPhone' => '5555550101',
                    'EmployerAddress' => [
                        'StreetAddress' => '1 Fixture Ave',
                        'StreetAddress2' => '',
                        'City' => 'Testville',
                        'State' => 'IL',
                        'PostalCode' => '60085',
                    ],
                ],
                'PreviousEmploymentInformation' => [
                    'EmployerName' => '',
                    'DurationYears' => 0,
                    'DurationMonths' => 0,
                    'EmployerContactPhone' => '',
                    'EmployerAddress' => [
                        'StreetAddress' => '',
                        'StreetAddress2' => '',
                        'City' => '',
                        'State' => '',
                        'PostalCode' => '',
                    ],
                ],
                'BankInformation' => [
                    'OtherMonthlyIncome' => 0.0,
                    'OtherMonthlyIncomeSource' => '',
                ],
            ],
            $creditApp->personalInformation
        );

        $this->assertSame(
            [
                'DateOfBirth' => '1978-04-08T00:00:00Z',
                'State' => 'IL',
            ],
            $creditApp->licenseData
        );
    }

    public static function schemas(): iterable
    {
        yield ['Own', 'Homeowner', 'Self Employed', 'Employed', 'Weekly', 'Weekly'];
        yield ['Mortgage', 'Homeowner', 'Self-Employed', 'Employed', ' Bi-Weekly ', 'BiWeekly'];
        yield ['Own Free & Clear', 'Homeowner', 'Military', 'Active Military', 'Monthly', 'Monthly'];
        yield ['Rent', 'Rent', 'Active Military', 'Active Military', ' yEaRlY ', 'Annual'];
        yield ['Renting', 'Rent', 'Contract', 'Employed'];
        yield ['Relative', 'Family', 'Contractor', 'Employed'];
        yield ['With Relatives', 'Family', 'Full Time', 'Employed'];
        yield [' WITH RELATIVES ', 'Family', 'Part Time', 'Employed'];
        yield [' mOrTgAgE ', 'Homeowner', ' cONtRACtor ', 'Employed'];
        yield ['Other', 'Other', 'Seasonal', 'Employed'];
        yield ['', 'Other', 'Temporary', 'Employed', ''];
        yield [null, 'Other', 'Employed', 'Employed', null];
        yield ['unknown', 'Other', 'Retired', 'Retired'];
        yield ['Own', 'Homeowner', 'Unemployed', 'Unemployed'];
        yield ['Own', 'Homeowner', 'Not Applicable', 'Unemployed'];
        yield [null, 'Other', null, 'Other'];
        yield ['', 'Other', '', 'Other'];
        yield ['?', 'Other', '?', 'Other'];
    }

    #[DataProvider('schemas')]
    public function testSharedSchemas(
        ?string $residence,
        string $housing,
        ?string $employment,
        string $status,
        ?string $interval = 'unknown',
        string $income = 'Monthly'
    ): void {
        foreach (['credit-app', 'co-signer', 'business-credit-app'] as $verb) {
            $business = $verb === 'business-credit-app';
            $payload = $business ? $this->businessPayload() : $this->basePayload();
            $payload['verb'] = $verb;
            $home = $business ? 'cojoint' : 'housing';
            $job = $business ? 'cojoint' : 'financial';
            $payload['data']['form'][$home]['residence_type'] = $residence;
            $payload['data']['form'][$home]['county'] = ' North ';
            $payload['data']['form'][$home]['previous_address'] = '1 Test Lane';
            $payload['data']['form'][$home]['previous_county'] = ' South ';
            $payload['data']['form'][$job]['employment_status'] = $employment;
            $payload['data']['form'][$job]['gross_income'] = 100;
            $payload['data']['form'][$job]['income_interval'] = $interval;
            $app = CreditApp::fromMessage($this->buildMessageFromPayload($payload));
            $this->assertSame(['North', 'South'], array_column($app->address, 'County'));
            $this->assertSame($housing, $app->personalInformation['HousingInformation']['HousingType']);
            $current = $app->personalInformation['CurrentEmploymentInformation'];
            $this->assertSame($status, $current['EmploymentStatusType']);
            $this->assertSame($income, $current['IncomeType']);
        }
    }

    public function testInvalidCountyIsOmittedAndPreviousCountyDoesNotCreateAnAddress(): void
    {
        $payload = $this->basePayload();
        unset($payload['data']['form']['housing']['residence_type']);
        $payload['data']['form']['housing']['previous_county'] = 'South';
        foreach ([null, '', '  ', ['name' => 'North'], 42] as $invalid) {
            $payload['data']['form']['housing']['county'] = $invalid;
            $app = CreditApp::fromMessage($this->buildMessageFromPayload($payload));
            $this->assertCount(1, $app->address);
            $this->assertArrayNotHasKey('County', $app->address[0]);
            $this->assertSame('Other', $app->personalInformation['HousingInformation']['HousingType']);
        }
    }

    public function testPreviousAddressIsAppendedWhenProvided(): void
    {
        $payload = $this->basePayload();
        $payload['data']['form']['housing']['previous_address'] = '500 Old Lane';
        $payload['data']['form']['housing']['previous_address_line2'] = 'Apt 2';
        $payload['data']['form']['housing']['previous_state'] = ['id' => '0', 'name' => 'Wisconsin', 'code' => 'WI'];
        $payload['data']['form']['housing']['previous_city'] = ['name' => 'Milwaukee'];
        $payload['data']['form']['housing']['previous_zip_code'] = '53202';
        $payload['data']['form']['housing']['previous_time_at_address'] = '3.5';

        $creditApp = CreditApp::fromMessage($this->buildMessageFromPayload($payload));

        $this->assertCount(2, $creditApp->address);
        $this->assertSame(
            [
                'AddressId' => 1,
                'AddressType' => 'Previous',
                'StreetAddress' => '500 Old Lane',
                'StreetAddress2' => 'Apt 2',
                'State' => 'WI',
                'City' => 'Milwaukee',
                'PostalCode' => '53202',
                'Duration' => '3.5',
            ],
            $creditApp->address[1]
        );
    }

    public function testDriversLicensePopulatesLicenseData(): void
    {
        $payload = $this->basePayload();
        $payload['data']['form']['personal']['drivers_license'] = 'C123456789';
        $payload['data']['form']['personal']['drivers_license_state'] = ['code' => 'IL'];

        $creditApp = CreditApp::fromMessage($this->buildMessageFromPayload($payload));

        $this->assertSame(
            [
                'DateOfBirth' => '1978-04-08T00:00:00Z',
                'LicenseID' => 'C123456789',
                'Country' => 'US',
                'State' => 'IL',
            ],
            $creditApp->licenseData
        );
    }

    public function testWithoutDobOmitsLicenseDateOfBirthAndPersonalDatesIsEmpty(): void
    {
        $payload = $this->basePayload();
        unset($payload['data']['form']['personal']['dob']);

        $creditApp = CreditApp::fromMessage($this->buildMessageFromPayload($payload));

        $this->assertSame([], $creditApp->personalInformation['PersonalDates']);
        $this->assertArrayNotHasKey(
            'DateOfBirth',
            $creditApp->licenseData,
            'empty-string DateOfBirth is what crashes VinSolution PersonalDatesContainsDateOfBirth'
        );
    }

    public function testUnparseableDobTreatedAsMissing(): void
    {
        $payload = $this->basePayload();
        $payload['data']['form']['personal']['dob'] = 'not-a-date';

        $creditApp = CreditApp::fromMessage($this->buildMessageFromPayload($payload));

        $this->assertSame([], $creditApp->personalInformation['PersonalDates']);
        $this->assertArrayNotHasKey('DateOfBirth', $creditApp->licenseData);
    }

    /**
     * Real submission shape that crashed in production: the customer never filled the employment
     * step, so `financial` carries only `income_interval` — no `current_employer_phone`, no
     * `previous_employer_phone`. Those two were read without a null-coalesce and warned on every
     * submission.
     */
    public function testMinimalFinancialSectionWithoutEmployerPhones(): void
    {
        $company = Companies::first();
        $company->set(ConfigurationEnum::DEFAULT_STATE_KEY->value, 'FL');

        $creditApp = CreditApp::fromMessage(
            $this->buildMessageFromPayload($this->minimalFinancialPayload(), $company)
        );

        $this->assertSame('', $creditApp->personalInformation['CurrentEmploymentInformation']['EmployerContactPhone']);
        $this->assertSame('', $creditApp->personalInformation['PreviousEmploymentInformation']['EmployerContactPhone']);

        $this->assertSame(
            [
                [
                    'AddressId' => 0,
                    'AddressType' => 'Primary',
                    'StreetAddress' => '100 Fixture Ave',
                    'StreetAddress2' => '',
                    'City' => 'Chicago',
                    'State' => 'IL',
                    'PostalCode' => '60644',
                    'Duration' => '6.0',
                ],
            ],
            $creditApp->address
        );

        $this->assertSame(
            [
                'HousingType' => 'Rent',
                'DurationYears' => 6,
                'DurationMonths' => 0,
                'Expense' => 722.0,
            ],
            $creditApp->personalInformation['HousingInformation']
        );

        // employment_status absent -> Other; the employer address falls back to the company default state
        $this->assertSame(
            [
                'JobTitle' => '',
                'EmploymentStatusType' => 'Other',
                'DurationYears' => 0,
                'DurationMonths' => 0,
                'EmployerName' => '',
                'IncomeType' => 'Monthly',
                'Income' => 0.0,
                'EmployerContactPhone' => '',
                'EmployerAddress' => [
                    'StreetAddress' => '',
                    'StreetAddress2' => '',
                    'City' => '',
                    'State' => 'FL',
                    'PostalCode' => '',
                ],
            ],
            $creditApp->personalInformation['CurrentEmploymentInformation']
        );
    }

    /**
     * Blank previous_* housing keys must not append a second address — the empty `previous_state`
     * is a string here, not the {id,name,code} array the populated shape uses.
     */
    public function testBlankPreviousAddressKeysDoNotAppendSecondAddress(): void
    {
        $creditApp = CreditApp::fromMessage(
            $this->buildMessageFromPayload($this->minimalFinancialPayload())
        );

        $this->assertCount(1, $creditApp->address);
    }

    /**
     * PushCreditAppAction stores this on People. HasCustomFields::setInRedis only json_encodes
     * arrays — handing it the Data object sends it to Redis::hSet raw and fatals with
     * "could not be converted to string", before the VinSolution PUT ever fires.
     */
    public function testCreditAppIsStorableAsCustomFieldOnlyAsArray(): void
    {
        $company = Companies::first();
        $creditApp = CreditApp::fromMessage(
            $this->buildMessageFromPayload($this->minimalFinancialPayload(), $company)
        );

        $key = 'test_credit_app_storage';
        $company->set($key, $creditApp->toArray());

        $stored = $company->get($key);

        $this->assertIsArray($stored);
        $this->assertSame($creditApp->address, $stored['address']);
        $this->assertSame($creditApp->licenseData, $stored['licenseData']);

        // assertEquals, not assertSame: the Redis json round-trip returns integral floats
        // (Expense 722.0, Income 0.0) as ints. Harmless here — the VinSolution PUT reads
        // $creditApp->personalInformation directly, never this stored copy.
        $this->assertEquals($creditApp->personalInformation, $stored['personalInformation']);
    }

    public function testBusinessCreditAppMapsTheOfficerToTheSameFields(): void
    {
        $company = Companies::first();
        $company->set(ConfigurationEnum::DEFAULT_STATE_KEY->value, 'FL');

        $creditApp = CreditApp::fromMessage(
            $this->buildMessageFromPayload($this->businessPayload(), $company)
        );

        $this->assertSame(
            [
                [
                    'AddressId' => 0,
                    'AddressType' => 'Primary',
                    'StreetAddress' => '200 Officer Dr',
                    'StreetAddress2' => '',
                    'City' => 'Testville',
                    'State' => 'IL',
                    'PostalCode' => '60002',
                    'Duration' => '5.0',
                ],
            ],
            $creditApp->address
        );

        $this->assertSame(
            [
                'ContactId' => 0,
                'Ssn' => '000000000',
                'PersonalDates' => [
                    ['DateType' => 'DateOfBirth', 'DateValue' => '1970-03-15T00:00:00Z'],
                ],
                'HousingInformation' => [
                    'HousingType' => 'Homeowner',
                    'DurationYears' => 5,
                    'DurationMonths' => 0,
                    'Expense' => 1000.0,
                ],
                'CurrentEmploymentInformation' => [
                    'JobTitle' => 'Manager',
                    'EmploymentStatusType' => 'Employed',
                    'DurationYears' => 3,
                    'DurationMonths' => 0,
                    'EmployerName' => 'Fixture Trading LLC',
                    'IncomeType' => 'Monthly',
                    'Income' => 50000.0,
                    'EmployerContactPhone' => '5555550101',
                    'EmployerAddress' => [
                        'StreetAddress' => '1 Fixture Ave',
                        'StreetAddress2' => '',
                        'City' => 'Worktown',
                        'State' => 'IL',
                        'PostalCode' => '600850001',
                    ],
                ],
                'PreviousEmploymentInformation' => [
                    'EmployerName' => '',
                    'DurationYears' => 0,
                    'DurationMonths' => 0,
                    'EmployerContactPhone' => '',
                    'EmployerAddress' => [
                        'StreetAddress' => '',
                        'StreetAddress2' => '',
                        'City' => '',
                        'State' => '',
                        'PostalCode' => '',
                    ],
                ],
                'BankInformation' => [
                    'OtherMonthlyIncome' => 500.0,
                    'OtherMonthlyIncomeSource' => 'Rental Income ',
                ],
            ],
            $creditApp->personalInformation
        );

        $this->assertSame(
            [
                'DateOfBirth' => '1970-03-15T00:00:00Z',
                'State' => 'IL',
            ],
            $creditApp->licenseData
        );
    }

    public function testBusinessOfficerPreviousHomeIsNotReadAsPreviousEmployer(): void
    {
        $payload = $this->businessPayload();
        $payload['data']['form']['cojoint']['previous_address'] = '500 Old Lane';
        $payload['data']['form']['cojoint']['previous_state'] = ['id' => '3625', 'name' => 'Illinois', 'code' => 'IL'];
        $payload['data']['form']['cojoint']['previous_city'] = ['name' => 'Oldtown'];
        $payload['data']['form']['cojoint']['previous_zip_code'] = '60644';
        $payload['data']['form']['cojoint']['previous_time_at_address'] = '2.0';

        $creditApp = CreditApp::fromMessage($this->buildMessageFromPayload($payload));

        $this->assertSame('500 Old Lane', $creditApp->address[1]['StreetAddress']);
        $this->assertSame('Oldtown', $creditApp->address[1]['City']);
        $this->assertSame(
            [
                'StreetAddress' => '',
                'StreetAddress2' => '',
                'City' => '',
                'State' => '',
                'PostalCode' => '',
            ],
            $creditApp->personalInformation['PreviousEmploymentInformation']['EmployerAddress']
        );
    }

    /**
     * Real submission shape from a dealer whose business form asks the officer for no income, no
     * home address and offers "Employed" as the status. PII replaced with synthetic values.
     */
    public function testBusinessFormWithoutOfficerIncomeUsesTheBusinessAnnualIncome(): void
    {
        $creditApp = CreditApp::fromMessage($this->buildMessageFromPayload($this->shortBusinessPayload()));
        $employment = $creditApp->personalInformation['CurrentEmploymentInformation'];

        $this->assertSame(75000.0, $employment['Income']);
        $this->assertSame('Annual', $employment['IncomeType']);
        $this->assertSame('Employed', $employment['EmploymentStatusType']);
        $this->assertSame('', $creditApp->address[0]['StreetAddress']);
    }

    public function testBusinessFormCarriesTheCompanyNameAndANoteWithoutTheAccountNumber(): void
    {
        $creditApp = CreditApp::fromMessage($this->buildMessageFromPayload($this->shortBusinessPayload()));

        $this->assertSame('Fixture Moments LLC', $creditApp->companyName);
        $this->assertSame(
            "Business Credit App details\nBusiness: Fixture Moments LLC\nContact: Test Customer\nTitle: CEO"
                . "\nOpen date: 7-December-2026\nBusiness phone: 5555550100\nGross annual income: 75000"
                . "\nBank: Fixture Bank\nAccount type: Checking\nBank officer: Test Officer"
                . "\nBank phone: 5555550102",
            $creditApp->businessNote
        );
        $this->assertStringNotContainsString('000111222333', (string) $creditApp->businessNote);
    }

    public function testPersonalCreditAppHasNoCompanyNameOrBusinessNote(): void
    {
        $creditApp = CreditApp::fromMessage($this->buildMessageFromPayload($this->basePayload()));

        $this->assertNull($creditApp->companyName);
        $this->assertNull($creditApp->businessNote);
    }

    protected function shortBusinessPayload(): array
    {
        return [
            'visitor_id' => '00000000-0000-0000-0000-000000000000',
            'verb' => 'business-credit-app',
            'status' => 'submitted',
            'data' => [
                'form' => [
                    'personal' => [
                        'business_name' => 'Fixture Moments LLC',
                        'first_name' => 'Test',
                        'last_name' => 'Customer',
                        'title' => 'CEO',
                        'open_date' => '7-December-2026',
                        'phone' => '5555550100',
                        'gross_income' => '75000',
                    ],
                    'bank' => [
                        'account_type' => 'Checking',
                        'account_number' => '000111222333',
                        'name' => 'Fixture Bank',
                        'officer_contact_name' => 'Test Officer',
                        'phone_number' => '5555550102',
                    ],
                    'cojoint' => [
                        'first_name' => 'Test',
                        'last_name' => 'Customer',
                        'mobile_number' => '5555550100',
                        'time_at_address' => '7.0',
                        'employment_status' => 'Employed',
                        'current_employment_title' => 'Finance Director',
                        'current_employer' => 'Fixture Auto Group',
                        'current_employer_phone' => '5555550101',
                        'years_at_current_employment' => '6.0',
                        'other_income' => null,
                    ],
                ],
            ],
        ];
    }

    /**
     * Mirrors a production business-credit-app submission: the company under `personal`, the
     * officer flattened under `cojoint`. PII replaced with synthetic values.
     */
    protected function businessPayload(): array
    {
        $illinois = ['id' => '3625', 'name' => 'Illinois', 'code' => 'IL'];

        return [
            'visitor_id' => '00000000-0000-0000-0000-000000000000',
            'verb' => 'business-credit-app',
            'status' => 'submitted',
            'data' => [
                'form' => [
                    'personal' => [
                        'business_name' => 'Fixture Trading LLC',
                        'tax_id' => '000000000',
                        'business_officer_ownership_percent' => '0',
                        'business_phone_number' => '5555550101',
                        'address' => '1 Fixture Ave',
                        'state' => $illinois,
                        'city' => 'Worktown',
                        'county' => 'Test',
                        'zip_code' => '60085',
                    ],
                    'cojoint' => [
                        'last_name' => 'Customer',
                        'first_name' => 'Test',
                        'middle_name' => 'Q',
                        'ssn' => '000000000',
                        'dob' => '15-March-1970',
                        'relationship_type' => 'Self',
                        'address' => '200 Officer Dr',
                        'city' => 'Testville',
                        'state' => $illinois,
                        'zip_code' => '60002',
                        'home_number' => '5555550100',
                        'mobile_number' => '5555550100',
                        'email' => 'test+officer@example.test',
                        'residence_type' => 'Own',
                        'rent' => '1000',
                        'time_at_address' => '5.0',
                        'previous_address' => '',
                        'previous_state' => '',
                        'previous_city' => '',
                        'previous_zip_code' => '',
                        'previous_time_at_address' => '',
                        'employment_status' => 'Full Time',
                        'current_employment_title' => 'Manager',
                        'current_employer' => 'Fixture Trading LLC',
                        'current_employer_phone' => '5555550101',
                        'years_at_current_employment' => '3.0',
                        'current_employment_address' => '1 Fixture Ave',
                        'current_employment_city' => 'Worktown',
                        'current_employment_state' => $illinois,
                        'current_employment_zip_code' => '60085-0001',
                        'gross_income' => '50000',
                        'other_income' => '500',
                        'other_income_source' => 'Rental Income ',
                    ],
                    'signature' => [
                        'id' => 1,
                        'name' => 'business-credit-app-signature.png',
                    ],
                ],
            ],
        ];
    }

    /**
     * Mirrors the production payload that exposed the missing-key warnings: employment step never
     * filled, blank previous-address keys. PII replaced with synthetic values.
     */
    protected function minimalFinancialPayload(): array
    {
        return [
            'visitor_id' => '00000000-0000-0000-0000-000000000000',
            'verb' => 'credit-app',
            'status' => 'submitted',
            'data' => [
                'form' => [
                    'personal' => [
                        'first_name' => 'Test',
                        'middle_name' => null,
                        'last_name' => 'Customer',
                        'dob' => '20-July-1980',
                        'mobile_number' => '5555550100',
                        'email' => 'test+customer@example.test',
                    ],
                    'housing' => [
                        'address' => '100 Fixture Ave',
                        'address_line2' => '',
                        'state' => ['id' => '3625', 'name' => 'Illinois', 'code' => 'IL'],
                        'city' => 'Chicago',
                        'zip_code' => '60644',
                        'residence_type' => 'Rent',
                        'rent' => '722',
                        'time_at_address' => '6.0',
                        'previous_address' => '',
                        'previous_address_line2' => '',
                        'previous_state' => '',
                        'previous_city' => '',
                        'previous_zip_code' => '',
                        'previous_time_at_address' => '',
                    ],
                    'financial' => [
                        'income_interval' => 'Monthly',
                    ],
                ],
            ],
        ];
    }

    protected function buildMessageFromPayload(array $payload, ?Companies $company = null): Message
    {
        $message = new Message();
        $message->setRawAttributes(['message' => json_encode($payload)], sync: true);
        $message->setRelation('company', $company ?? Companies::first());

        return $message;
    }

    /**
     * Mirrors the real credit-app submission shape with obviously-synthetic PII (RFC2606 domains,
     * 555 phone numbers, zeroed SSN). Field values are deliberately deterministic so the
     * full-shape assertSame below stays stable.
     */
    protected function basePayload(): array
    {
        return [
            'visitor_id' => '00000000-0000-0000-0000-000000000000',
            'data' => [
                'form' => [
                    'personal' => [
                        'first_name' => 'Test',
                        'middle_name' => 'Q',
                        'last_name' => 'Customer',
                        'dob' => '8-April-1978',
                        'ssn' => '000000000',
                        'mobile_number' => '5555550100',
                        'email' => 'test+customer@example.test',
                    ],
                    'housing' => [
                        'address' => '123 Test St',
                        'state' => ['id' => '3625', 'name' => 'Illinois', 'code' => 'IL'],
                        'city' => 'Testville',
                        'zip_code' => '60002',
                        'residence_type' => 'Mortgage',
                        'rent' => '2600',
                        'time_at_address' => '21.0',
                    ],
                    'financial' => [
                        'employment_status' => 'Full Time',
                        'current_employment_title' => 'QA Engineer',
                        'current_employer' => 'Acme Test Corp',
                        'current_employer_address_line1' => '1 Fixture Ave',
                        'state' => ['id' => '3625', 'name' => 'Illinois', 'code' => 'IL'],
                        'city' => 'Testville',
                        'zip_code' => '60085',
                        'current_employer_phone' => '5555550101',
                        'previous_employer_phone' => '',
                        'years_at_current_employment' => '28.0',
                        'gross_income' => '97500',
                    ],
                ],
            ],
        ];
    }
}
