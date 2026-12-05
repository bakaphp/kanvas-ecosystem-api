<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\BoostedCrm;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\BoostedCrm\Activities\SendLeadToBoostedCrmActivity;
use Kanvas\Connectors\BoostedCrm\Enums\ConfigurationEnum;
use Kanvas\Connectors\BoostedCrm\Enums\CustomFieldEnum;
use Kanvas\Connectors\BoostedCrm\Handlers\BoostedCrmHandler;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Regions\Models\Regions;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Tests\Connectors\Traits\HasIntegrationCompany;
use Tests\TestCase;
use Workflow\Models\StoredWorkflow;

final class SendLeadToBoostedCrmActivityTest extends TestCase
{
    use DatabaseTransactions;
    use HasIntegrationCompany;

    private const string WEBHOOK_URL = 'https://www.zohoapis.com/crm/v7/functions/applypath_to_zoho/actions/execute';
    private const string API_KEY = 'test-zapikey-123';

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'crm', 'inventory'];

    private Apps $kanvasApp;
    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $user = auth()->user();
        $this->company = $user->getCurrentCompany();

        $this->setIntegration(
            $this->kanvasApp,
            IntegrationsEnum::BOOSTED_CRM,
            BoostedCrmHandler::class,
            $this->company,
            $user
        );

        $this->company->set(ConfigurationEnum::API_KEY->value, self::API_KEY);
    }

    public function testSendsTheFormSubmissionInTheirFieldNames(): void
    {
        $lead = $this->lead([
            CustomFieldEnum::SEND_TO_BOOSTED_CRM->value => true,
            'Company_Name' => 'Sample Holdings LLC',
            'Source' => 'ApplyPath 3',
            'Lead_Source' => 'Apply Path',
            'Amount_Requested' => '$50,000',
            'Verifiable_Income' => '120000',
            'Credit_Score' => '700-749',
            'Date_Of_Birth' => '06/15/1985',
            'Credit_Pull_Approved' => 'true',
            'I_understand' => true,
            'Do_you_have_a_Co_Applicant_1' => 'No',
            'Address_1_City' => 'Dallas',
            'Address_1_State_Province' => 'Texas',
            'IP_Address' => '203.0.113.10',
            'SubID' => 'SUB-001',
            'Zoho_Forms' => 'Record Came From ApplyPath3 3rd party Landing Page(webhook)',
        ]);
        $this->fakeSuccess();

        $result = $this->runActivity($lead);

        $this->assertSame('Lead sent to Boosted CRM', $result['message']);
        $this->assertNotNull($lead->get(CustomFieldEnum::SENT_AT->value));

        $people = $lead->people;
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($people) {
            $body = $request->data();
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return strtok($request->url(), '?') === self::WEBHOOK_URL
                && $query === ['auth_type' => 'apikey', 'zapikey' => self::API_KEY]
                && $body['First_Name'] === $people->firstname
                && $body['Last_Name'] === $people->lastname
                && $body['Email_Address'] === $people->getEmails()->first()->value
                && $body['Company_Name'] === 'Sample Holdings LLC'
                && $body['Source'] === 'ApplyPath 3'
                && $body['Amount_Requested'] === 50000
                && $body['Verifiable_Income'] === 120000
                && $body['Date_Of_Birth'] === '1985-06-15'
                && $body['Credit_Pull_Approved'] === true
                && $body['I_understand'] === true
                && $body['Do_you_have_a_co_applicant1'] === false
                && $body['Address_1_City'] === 'Dallas'
                && $body['SubID'] === 'SUB-001'
                && ! array_key_exists('Address_1_Zip_Postal_Code', $body);
        });
    }

    public function testSkipsALeadWhoseFormDidNotAskForIt(): void
    {
        $lead = $this->lead(['Source' => 'Another Form']);
        Http::fake();

        $result = $this->runActivity($lead);

        $this->assertStringContainsString('skipping', $result['message']);
        $this->assertNull($lead->get(CustomFieldEnum::SENT_AT->value));
        Http::assertNothingSent();
    }

    public function testSendsALeadOnlyOnce(): void
    {
        $lead = $this->lead([CustomFieldEnum::SEND_TO_BOOSTED_CRM->value => 'yes']);
        $this->fakeSuccess();

        $this->runActivity($lead);
        $second = $this->runActivity($lead);

        $this->assertStringContainsString('already sent', $second['message']);
        Http::assertSentCount(1);
    }

    public function testARejectedCallIsNotMarkedSent(): void
    {
        $lead = $this->lead([CustomFieldEnum::SEND_TO_BOOSTED_CRM->value => true]);
        Http::fake([
            'www.zohoapis.com/*' => Http::response(['code' => 'INVALID_API_KEY', 'message' => 'Invalid key'], 401),
        ]);

        $this->runActivity($lead);

        $this->assertNull($lead->get(CustomFieldEnum::SENT_AT->value));
    }

    public function testARedirectIsNotFollowed(): void
    {
        $lead = $this->lead([CustomFieldEnum::SEND_TO_BOOSTED_CRM->value => true]);
        Http::fake([
            'www.zohoapis.com/*' => Http::response('', 302, ['Location' => 'https://example.com/elsewhere']),
            '*' => Http::response(['code' => 'success'], 200),
        ]);

        $this->runActivity($lead);

        Http::assertSentCount(1);
        $this->assertNull($lead->get(CustomFieldEnum::SENT_AT->value));
    }

    public function testThePersonsAddressWinsAndAPlaceholderStreetFallsBackToTheForm(): void
    {
        $lead = $this->lead([
            CustomFieldEnum::SEND_TO_BOOSTED_CRM->value => true,
            'Address_1_Street_Address' => '123 Main Street',
            'Address_1_City' => 'Dallas',
        ]);
        $lead->people->address()->create([
            'address' => 'Not Provided',
            'city' => 'Miami',
            'state' => 'FL',
            'zip' => '33101',
            'is_default' => 1,
            'city_id' => 0,
            'state_id' => 0,
            'countries_id' => 0,
        ]);
        $this->fakeSuccess();

        $this->runActivity($lead);

        Http::assertSent(
            fn (Request $request) => $request->data()['Address_1_Street_Address'] === '123 Main Street'
                && $request->data()['Address_1_City'] === 'Miami'
                && $request->data()['Address_1_Zip_Postal_Code'] === '33101'
        );
    }

    public function testSetupRequiresTheKey(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Boosted CRM api_key is required');

        $this->handler(['api_key' => ' '])->setup();
    }

    public function testSetupStoresTheKey(): void
    {
        $this->company->del(ConfigurationEnum::API_KEY->value);

        $this->assertTrue($this->handler(['api_key' => ' ' . self::API_KEY . ' '])->setup());
        $this->assertSame(self::API_KEY, $this->company->get(ConfigurationEnum::API_KEY->value));
    }

    private function handler(array $data): BoostedCrmHandler
    {
        return new BoostedCrmHandler(
            $this->kanvasApp,
            $this->company,
            Regions::getDefault($this->company, $this->kanvasApp),
            $data
        );
    }

    private function lead(array $customFields): Lead
    {
        $user = auth()->user();

        $people = People::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withUserId($user->getId())
            ->withCompanyId($this->company->getId())
            ->withContacts(canUseFakeInfo: false)
            ->create();

        $lead = Lead::factory()
            ->withUserId($user->getId())
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->withPeopleId($people->getId())
            ->create();

        foreach ($customFields as $key => $value) {
            $lead->set($key, $value);
        }

        return $lead;
    }

    private function fakeSuccess(): void
    {
        Http::fake([
            'www.zohoapis.com/*' => Http::response([
                'code' => 'success',
                'details' => ['output' => 'ok', 'output_type' => 'string', 'id' => '1'],
                'message' => 'function executed successfully',
            ], 200),
        ]);
    }

    private function runActivity(Lead $lead): array
    {
        $activity = new SendLeadToBoostedCrmActivity(
            0,
            now()->toDateTimeString(),
            new StoredWorkflow(),
            []
        );

        return $activity->execute($lead, $this->kanvasApp, []);
    }
}
