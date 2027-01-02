<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Actions\PullLeadAction;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Exceptions\ApiPausedException;
use Kanvas\Connectors\VinSolution\Exceptions\ContactNotFoundException;
use Kanvas\Connectors\VinSolution\Exceptions\VinSolutionException;
use Kanvas\Connectors\VinSolution\Leads\LeadDetailClient;
use Kanvas\Connectors\VinSolution\Services\SessionLeadReader;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadAttempt;
use Override;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Connectors\Traits\CreatesVinSolutionAppointmentLead;
use Tests\Connectors\Traits\PausesVinSolutionApi;
use Tests\TestCase;

/**
 * Commits for real and cleans up after: the sync finds a lead through a join across two databases, which
 * does not see a custom field saved inside a test's open transaction.
 */
final class PullLeadFromSessionTest extends TestCase
{
    use CreatesVinSolutionAppointmentLead;
    use PausesVinSolutionApi;

    private const int DEALER = 50010;

    private Companies $company;
    private int $vinLeadId;
    private int $customerId;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->company = auth()->user()->getCurrentCompany();
        $this->company->set(ConfigurationEnum::COMPANY->value, (string) self::DEALER);
        $this->company->set(ConfigurationEnum::SESSION_COOKIES->value, 'ASP.NET_SessionId=x');
        $this->company->timezone = 'America/Chicago';
        $this->vinLeadId = random_int(100_000_000, 999_999_999);
        $this->customerId = random_int(100_000_000, 999_999_999);
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->company->del(ConfigurationEnum::COMPANY->value);
        $this->company->del(ConfigurationEnum::SESSION_COOKIES->value);

        foreach ($this->savedLeads() as $lead) {
            $lead->attempts()->forceDelete();
            $lead->people?->deleteQuietly();
            $lead->deleteQuietly();
        }

        parent::tearDown();
    }

    public function testALeadIsCreatedOnceAndThenUpdated(): void
    {
        $first = $this->pull($this->detail());
        $second = $this->pull($this->detail(['leadStatusTypeName' => 'Lost']));

        $this->assertSame($first[0]['id'], $second[0]['id']);
        $this->assertCount(1, $this->savedLeads());

        $lead = Lead::getById((int) $first[0]['id']);
        $this->assertSame('Pat', $lead->firstname);
        $this->assertSame('Example', $lead->lastname);
        $this->assertSame('Lost', $lead->statusName());
        $this->assertSame((string) $this->vinLeadId, (string) $lead->get(CustomFieldEnum::LEADS->value));
        $this->assertSame(
            (string) $this->customerId,
            (string) $lead->people->get(CustomFieldEnum::CONTACT->value)
        );
        $this->assertSame('Example Site', $lead->source?->name);
        $this->assertSame('Morgan Manager', $lead->get(CustomFieldEnum::LEAD_MANAGER->value));
        $this->assertSame(1, $lead->people->getCellPhones()->count());
    }

    public function testACustomerWhoOptedOutThereIsOptedOutHere(): void
    {
        $result = $this->pull($this->detail(), preferences: ['consentStatus' => 'OptedOut']);

        $people = Lead::getById((int) $result[0]['id'])->people;
        $this->assertTrue($people->getCellPhones()->first()->isOptedOut());
        $this->assertFalse($people->getEmails()->first()->isOptedOut());
    }

    public function testAnAnswerWithoutTheEmailChoiceSaysNothingAboutIt(): void
    {
        $read = $this->reader($this->detail(), [], ['doNotEmail' => null])->read($this->vinLeadId);

        $this->assertNull($read->contact->information['DoNotEmail']);
    }

    public function testAnAnswerThatIsNotALeadIsNotAMissingLead(): void
    {
        $client = new LeadDetailClient(new GuzzleClient(['handler' => HandlerStack::create(new MockHandler([
            new Response(404),
            new Response(200, [], '<html>Back soon</html>'),
        ]))]));

        $this->assertNull($client->lead('token', $this->vinLeadId));
        $this->expectException(VinSolutionException::class);
        $client->lead('token', $this->vinLeadId);
    }

    public function testWithoutThePreferencesNothingIsSaved(): void
    {
        $this->expectException(ContactNotFoundException::class);

        $this->pull($this->detail(), preferences: null);
    }

    public function testALeadOfAnotherDealerOfTheSameLoginIsRefused(): void
    {
        $this->expectException(VinSolutionException::class);

        $this->pull($this->detail(['dealerId' => 50999]));
    }

    public function testACompanyWithNoSessionIsPaused(): void
    {
        $this->company->del(ConfigurationEnum::SESSION_COOKIES->value);

        $this->expectException(ApiPausedException::class);

        $this->pull($this->detail());
    }

    #[TestWith(['2026-01-02T07:59:00Z', '2026-01-02T01:59:00Z'])]
    #[TestWith(['2026-03-08T12:30:00Z', '2026-03-08T06:30:00Z'], 'the night clocks go forward')]
    #[TestWith(['2026-11-01T10:30:00Z', '2026-11-01T05:30:00Z'], 'the night clocks go back')]
    public function testTheirCreationTimeIsCorrected(string $theirs, string $real): void
    {
        $read = $this->reader($this->detail(['createdUtc' => $theirs]), [])->read($this->vinLeadId);

        $this->assertSame($real, $read->lead['CreatedUtc']);
    }

    public function testTheVehiclesComeFromThePayload(): void
    {
        $lead = Lead::getById((int) $this->pull($this->detail())[0]['id']);
        LeadAttempt::create([
            'companies_id' => $lead->companies_id,
            'apps_id' => $lead->apps_id,
            'leads_id' => $lead->getId(),
            'source' => 'vinsolution',
            'format' => 'adf',
            'processed' => 1,
            'request' => ['parsed' => ['Vehicles' => [
                ['Interest' => 3, 'Year' => 2018, 'Make' => 'Examplemobile', 'Model' => 'Old', 'Status' => 2],
                ['Interest' => 0, 'Year' => 2027, 'Make' => 'Examplemobile', 'Model' => 'New', 'Status' => 1],
            ]]],
        ]);

        $this->pull($this->detail());

        $vehicle = $lead->fresh()->get(CustomFieldEnum::VEHICLE_OF_INTEREST->value);
        $this->assertSame('New', $vehicle['model']);
        $this->assertTrue($vehicle['isNew']);
        $this->assertSame('Old', $lead->fresh()->get('vehicle_trade_id')['model']);
    }

    public function testAPayloadSentAsJsonBringsItsVehicleAndNoGuessedChecklist(): void
    {
        $this->company->set('enable_vehicle_checklist', 1);
        $lead = Lead::getById((int) $this->pull($this->detail())[0]['id']);
        LeadAttempt::create([
            'companies_id' => $lead->companies_id,
            'apps_id' => $lead->apps_id,
            'leads_id' => $lead->getId(),
            'source' => 'vinsolution',
            'format' => 'json',
            'processed' => 1,
            'request' => ['parsed' => null, 'raw' => ['Vehicles' => [
                ['Interest' => 'buy', 'Year' => 2027, 'Make' => 'Examplemobile', 'Model' => 'New'],
            ]]],
        ]);

        try {
            $this->pull($this->detail());
        } finally {
            $this->company->del('enable_vehicle_checklist');
        }

        $this->assertSame('New', $lead->fresh()->get(CustomFieldEnum::VEHICLE_OF_INTEREST->value)['model']);
        $this->assertNull($lead->fresh()->get('check_list_status'));
    }

    private function savedLeads(): Collection
    {
        return Lead::getByCustomFieldBuilder(CustomFieldEnum::LEADS->value, $this->vinLeadId, $this->company)->get();
    }

    private function pull(array $detail, ?array $preferences = []): array
    {
        $action = new class ($this->appWithVinSolutionPaused(), $this->company, auth()->user()) extends PullLeadAction {
            public SessionLeadReader $reader;

            #[Override]
            protected function sessionReader(): SessionLeadReader
            {
                return $this->reader;
            }

            // The payload and the appointments have their own tests, and would call VinSolutions here.
            #[Override]
            protected function readPayload(Lead $lead): void
            {
            }

            #[Override]
            protected function readAppointments(Lead $lead): void
            {
            }
        };
        $action->reader = $this->reader($detail, $preferences);

        return $action->execute(leadId: $this->vinLeadId);
    }

    private function reader(array $detail, ?array $preferences, array $choices = []): SessionLeadReader
    {
        $json = fn (array $body): Response => new Response(200, [], (string) json_encode($body));
        $handler = new MockHandler([
            $json(['leadDetail' => $detail]),
            $json([
                'first' => 'Pat',
                'last' => 'Example',
                'phones' => ['Home' => ['value' => '5555550102'], 'Cell' => ['value' => '5555550101']],
                'emails' => ['Primary' => ['value' => "pat{$this->customerId}@example.com"]],
                'addresses' => ['Primary' => [
                    'street1' => '1 Fixture Ave',
                    'city' => 'Testville',
                    'stateOrProvince' => 'IL',
                    'postalCode' => '60002',
                ]],
            ]),
            $preferences === null ? new Response(404) : $json(['contactDetail' => [
                'doNotCall' => false,
                'doNotEmail' => false,
                ...$choices,
                'phones' => [['type' => 'Cell', 'number' => '5555550101', 'consentStatus' => 'Unknown', ...$preferences]],
            ]]),
        ]);

        return new SessionLeadReader(
            $this->appWithVinSolutionPaused(),
            $this->company,
            new LeadDetailClient(new GuzzleClient(['handler' => HandlerStack::create($handler)])),
            $this->vinSolutionSessionReturning()
        );
    }

    private function detail(array $overrides = []): array
    {
        return [
            'leadId' => $this->vinLeadId,
            'customerId' => $this->customerId,
            'dealerId' => self::DEALER,
            'createdUtc' => '2026-01-02T07:59:00Z',
            'leadStatusTypeName' => 'Active',
            'leadTypeId' => 1,
            'leadTypeName' => 'Internet',
            'leadSourceId' => 71,
            'leadSourceName' => 'Example Site',
            'managerUserId' => 9,
            'managerName' => 'Morgan Manager',
            'contacted' => false,
            ...$overrides,
        ];
    }
}
