<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Salesforce;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Log;
use Kanvas\Approvals\Enums\ApprovalTriggerEnum;
use Kanvas\Approvals\Models\ApprovalPolicy;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Salesforce\Activities\RequestPeopleApprovalActivity;
use Kanvas\Connectors\Salesforce\Enums\ConfigurationEnum;
use Kanvas\Connectors\Salesforce\Enums\CustomFieldEnum;
use Kanvas\Connectors\Salesforce\Enums\PeopleSalesforceSyncApprovalTypeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadAttempt;
use Kanvas\Guild\Leads\Models\LeadVariantInterest;
use Kanvas\Guild\Leads\Services\LeadSummaryTextService;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * Covers only the Salesforce sync gate. The plain content-review approval
 * (Guild\Customers\Activities\RequestPeopleContentApprovalActivity) has its own test — the two Activities
 * are independent, so this one no longer touches `approve_people`.
 */
#[Group('serial')]
final class RequestPeopleApprovalActivityTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'crm'];

    public function testOpensCreateSyncTypeWhenPeopleIsNewToSalesforce(): void
    {
        $this->configureSummary('1');
        $this->mock(LeadSummaryTextService::class)->expects('generate')->andReturn('A contact will be created.');
        $app = app(Apps::class);
        $user = static::$cachedUser;
        $company = $user->getCurrentCompany();
        $this->seedSyncPolicies($app, $company);

        $product = Products::factory()->withAppId($app->getId())->withCompanyId($company->getId())->create();
        $variant = $product->variants()->first();

        $lead = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create();
        $attempt = $this->attempt(
            $app,
            $company,
            $lead,
            ['variant_id' => $variant->getId()],
        );

        $result = $this->requestApproval(
            $lead,
            $app,
            $company,
            $attempt,
        );

        $this->assertTrue($result['requested']);

        $sync = ApprovalRequest::find($result['approval_request_id']);
        $this->assertSame(PeopleSalesforceSyncApprovalTypeEnum::CREATE->value, $sync->approval_type);
        $this->assertNotNull($sync->payload['lead_variant_interest_id']);
        $this->assertSame($lead->getId(), $sync->payload['lead_id']);
        $this->assertSame($lead->people->getId(), $sync->payload['people_id']);
        $this->assertSame('A contact will be created.', $sync->payload['summary']);

        $interest = LeadVariantInterest::find($sync->payload['lead_variant_interest_id']);
        $this->assertSame($variant->getId(), $interest->variants_id);
        $this->assertSame($lead->getId(), $interest->leads_id);
    }

    public function testOpensUpdateSyncTypeWhenPeopleAlreadyHasASalesforceContactId(): void
    {
        $this->configureSummary('1');
        $this->mock(LeadSummaryTextService::class)->expects('generate')->andReturn('The contact will be updated.');
        $app = app(Apps::class);
        $user = static::$cachedUser;
        $company = $user->getCurrentCompany();
        $this->seedSyncPolicies($app, $company);

        $lead = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create();
        $lead->people->set(CustomFieldEnum::SALESFORCE_CONTACT_ID->value, '003xx000004TmiQAAS');
        $attempt = $this->attempt(
            $app,
            $company,
            $lead,
            [],
        );

        $result = $this->requestApproval(
            $lead,
            $app,
            $company,
            $attempt,
        );

        $sync = ApprovalRequest::find($result['approval_request_id']);
        $this->assertSame(PeopleSalesforceSyncApprovalTypeEnum::UPDATE->value, $sync->approval_type);
        $this->assertSame('The contact will be updated.', $sync->payload['summary']);
    }

    public function testSkipsVariantInterestSilentlyWhenVariantIdDoesNotExist(): void
    {
        $this->configureSummary('1');
        $this->mock(LeadSummaryTextService::class)->expects('generate')->andReturn('A contact will be created.');
        $app = app(Apps::class);
        $user = static::$cachedUser;
        $company = $user->getCurrentCompany();
        $this->seedSyncPolicies($app, $company);

        $lead = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create();
        $attempt = $this->attempt(
            $app,
            $company,
            $lead,
            ['variant_id' => 999999999],
        );

        $result = $this->requestApproval(
            $lead,
            $app,
            $company,
            $attempt,
        );

        $this->assertTrue($result['requested']);
        $this->assertSame(0, LeadVariantInterest::where('leads_id', $lead->getId())->count());

        $sync = ApprovalRequest::find($result['approval_request_id']);
        $this->assertNull($sync->payload['lead_variant_interest_id']);
        $this->assertSame('A contact will be created.', $sync->payload['summary']);
    }

    public function testOpensSyncApprovalWithoutAVariantInterestWhenPayloadHasNoProperty(): void
    {
        $this->configureSummary('0');
        $this->mock(LeadSummaryTextService::class)->shouldNotReceive('generate');
        $app = app(Apps::class);
        $user = static::$cachedUser;
        $company = $user->getCurrentCompany();
        $this->seedSyncPolicies($app, $company);

        $lead = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create();
        $attempt = $this->attempt(
            $app,
            $company,
            $lead,
            [
                'title' => 'Arfenis',
                'people' => [
                    'firstname' => 'Arfenis',
                    'lastname' => '',
                    'contacts' => [
                        ['contacts_types_id' => 1, 'value' => 'arfenis@mctekk.com'],
                        ['contacts_types_id' => 2, 'value' => '8292879675'],
                    ],
                ],
                'description' => null,
                'custom_fields' => [
                    'source' => 'contact',
                    'interests' => ['Purchase'],
                ],
            ],
        );

        $result = $this->requestApproval(
            $lead,
            $app,
            $company,
            $attempt,
        );

        $this->assertTrue($result['requested']);
        $this->assertSame(0, LeadVariantInterest::where('leads_id', $lead->getId())->count());
        $this->assertEquals([
            'lead_id' => $lead->getId(),
            'people_id' => $lead->people->getId(),
            'lead_variant_interest_id' => null,
        ], ApprovalRequest::find($result['approval_request_id'])->payload);
    }

    public function testDoesNotReopenWhenAlreadyPending(): void
    {
        $this->configureSummary('1');
        $this->mock(LeadSummaryTextService::class)->expects('generate')->andReturn('A contact will be created.');
        $app = app(Apps::class);
        $user = static::$cachedUser;
        $company = $user->getCurrentCompany();
        $this->seedSyncPolicies($app, $company);

        $lead = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create();
        $attempt = $this->attempt(
            $app,
            $company,
            $lead,
            [],
        );

        $first = $this->requestApproval(
            $lead,
            $app,
            $company,
            $attempt,
        );
        $second = $this->requestApproval(
            $lead,
            $app,
            $company,
            $this->attempt(
                $app,
                $company,
                $lead,
                [],
            ),
        );

        $this->assertTrue($first['requested']);
        $this->assertFalse($second['requested']);
        $this->assertSame('already pending', $second['reason']);
    }

    public function testSupersedesTheOlderPendingRequestWhenAutoRejectStalePendingIsEnabled(): void
    {
        $this->configureSummary('1');
        $this->mock(LeadSummaryTextService::class)->shouldReceive('generate')->twice()->andReturn(
            'First inquiry pending approval.',
            'Second inquiry pending approval.',
        );
        $app = app(Apps::class);
        $user = static::$cachedUser;
        $company = $user->getCurrentCompany();
        $this->seedSyncPolicies($app, $company);

        $lead = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create();
        $attempt = $this->attempt(
            $app,
            $company,
            $lead,
            [],
        );
        $first = $this->requestApproval(
            $lead,
            $app,
            $company,
            $attempt,
        );

        $secondLead = Lead::factory()
            ->withAppAndCompany($app->getId(), $company->getId())
            ->withPeopleId($lead->people->getId())
            ->create();
        $secondAttempt = $this->attempt(
            $app,
            $company,
            $secondLead,
            [],
        );
        $second = $this->requestApproval(
            $secondLead,
            $app,
            $company,
            $secondAttempt,
            ['auto_reject_stale_pending' => true],
        );

        $this->assertTrue($second['requested']);
        $this->assertNotSame($first['approval_request_id'], $second['approval_request_id']);

        $old = ApprovalRequest::find($first['approval_request_id']);
        $new = ApprovalRequest::find($second['approval_request_id']);

        $this->assertSame('rejected', $old->status->value);
        $this->assertSame('Superseded by a more recent approval request', $old->reason);
        $this->assertNull($old->resolved_by_users_id);
        $this->assertSame('pending', $new->status->value);
        $this->assertSame('Second inquiry pending approval.', $new->payload['summary']);
    }

    public function testAnAgentEditedPersonAlreadyInSalesforceOpensTheUpdateGate(): void
    {
        $this->configureSummary('1');
        $this->mock(LeadSummaryTextService::class)->shouldNotReceive('generate');
        $app = app(Apps::class);
        $company = static::$cachedUser->getCurrentCompany();
        $this->seedSyncPolicies($app, $company);

        $people = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create()->people;
        $people->set(CustomFieldEnum::SALESFORCE_CONTACT_ID->value, '003xx000004TmiQAAS');

        $result = $this->requestApproval($people, $app, $company);

        $sync = ApprovalRequest::find($result['approval_request_id']);
        $this->assertSame(PeopleSalesforceSyncApprovalTypeEnum::UPDATE->value, $sync->approval_type);
        $this->assertSame(['people_id' => $people->getId()], $sync->payload);
    }

    public function testAnAgentEditedPersonNotYetInSalesforceOpensTheCreateGateAndRespectsPending(): void
    {
        $this->configureSummary('1');
        $this->mock(LeadSummaryTextService::class)->shouldNotReceive('generate');
        $app = app(Apps::class);
        $company = static::$cachedUser->getCurrentCompany();
        $this->seedSyncPolicies($app, $company);

        $people = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create()->people;

        $first = $this->requestApproval($people, $app, $company);
        $second = $this->requestApproval($people, $app, $company);

        $this->assertSame(
            PeopleSalesforceSyncApprovalTypeEnum::CREATE->value,
            ApprovalRequest::find($first['approval_request_id'])->approval_type
        );
        $this->assertSame('already pending', $second['reason']);
    }

    public function testMissingSettingKeepsOriginalPayload(): void
    {
        $this->configureSummary(null);
        $this->mock(LeadSummaryTextService::class)->shouldNotReceive('generate');
        $app = app(Apps::class);
        $company = static::$cachedUser->getCurrentCompany();
        $this->seedSyncPolicies($app, $company);
        $lead = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create();

        $result = $this->requestApproval($lead, $app, $company);
        $this->assertEquals([
            'lead_id' => $lead->getId(),
            'people_id' => $lead->people->getId(),
            'lead_variant_interest_id' => null,
        ], ApprovalRequest::find($result['approval_request_id'])->payload);
    }

    public function testInvalidAttemptStillOpensWithoutAnEmptySummary(): void
    {
        $this->configureSummary('1');
        $this->mock(LeadSummaryTextService::class)->expects('generate')->andReturn(" \n ");
        $app = app(Apps::class);
        $company = static::$cachedUser->getCurrentCompany();
        $this->seedSyncPolicies($app, $company);
        $lead = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create();

        $result = $this->requestApproval(
            $lead,
            $app,
            $company,
            extraParams: ['attempt' => []],
        );
        $this->assertTrue($result['requested']);
        $this->assertArrayNotHasKey('summary', ApprovalRequest::find($result['approval_request_id'])->payload);
    }

    public function testNoGenerationWithoutPolicy(): void
    {
        $this->configureSummary('1');
        $this->mock(LeadSummaryTextService::class)->shouldNotReceive('generate');
        $app = app(Apps::class);
        $company = static::$cachedUser->getCurrentCompany();
        $lead = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create();

        $this->assertFalse($this->requestApproval($lead, $app, $company)['requested']);
    }

    public function testGenerationFailureStillOpensAndRetryDoesNotSupersedeIt(): void
    {
        $this->configureSummary('1');
        $app = app(Apps::class);
        $company = static::$cachedUser->getCurrentCompany();
        $this->seedSyncPolicies($app, $company);
        $lead = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create();
        $attempt = $this->attempt(
            $app,
            $company,
            $lead,
            [],
        );
        Log::spy();
        $this->mock(LeadSummaryTextService::class)->expects('generate')->andThrow(new RuntimeException('timeout'));
        $run = fn () => $this->requestApproval(
            $lead,
            $app,
            $company,
            $attempt,
            ['auto_reject_stale_pending' => true],
        );

        $first = $run();
        $this->assertTrue($first['requested']);
        $this->assertFalse($run()['requested']);
        $request = ApprovalRequest::find($first['approval_request_id']);
        $this->assertSame('pending', $request->status->value);
        $this->assertArrayNotHasKey('summary', $request->payload);
        Log::shouldHaveReceived('warning')->with('Salesforce approval summary generation failed', [
            'company_id' => $lead->companies_id,
            'lead_id' => $lead->getId(),
            'people_id' => $lead->people_id,
            'approval_type' => PeopleSalesforceSyncApprovalTypeEnum::CREATE->value,
            'exception' => RuntimeException::class,
        ])->once();
    }

    public function testRetriesReuseGeneratedSummaryAfterPersistenceFailure(): void
    {
        $this->configureSummary('1');
        $app = app(Apps::class);
        $company = static::$cachedUser->getCurrentCompany();
        $this->seedSyncPolicies($app, $company);
        $lead = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create();
        $attempt = $this->attempt(
            $app,
            $company,
            $lead,
            [],
        );
        $this->mock(LeadSummaryTextService::class)->expects('generate')->andReturn('A contact will be created.');
        $activity = Mockery::mock(RequestPeopleApprovalActivity::class)
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();
        $activity->expects('openOrSupersede')->andThrow(new RuntimeException('write failed'));
        $method = new ReflectionMethod(RequestPeopleApprovalActivity::class, 'requestApproval');
        try {
            $method->invokeArgs($activity, [$lead, $app, $company, ['attempt' => $attempt]]);
            $this->fail('Approval persistence errors must propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('write failed', $exception->getMessage());
        }

        $run = fn () => $this->requestApproval(
            $lead,
            $app,
            $company,
            $attempt,
            ['auto_reject_stale_pending' => true],
        );
        $result = $run();
        $this->assertFalse($run()['requested']);
        $request = ApprovalRequest::find($result['approval_request_id']);
        $this->assertSame('pending', $request->status->value);
        $this->assertSame('A contact will be created.', $request->payload['summary']);
    }

    private function configureSummary(?string $value): void
    {
        $company = static::$cachedUser->getCurrentCompany();
        $key = ConfigurationEnum::APPROVALS_LEAD_CONTEXT->value;
        $original = $company->get($key);
        $this->beforeApplicationDestroyed(
            fn () => $original === null ? $company->del($key) : $company->set($key, $original)
        );
        $value === null ? $company->del($key) : $company->set($key, $value);
    }

    private function requestApproval(
        Lead|People $entity,
        Apps $app,
        $company,
        ?LeadAttempt $attempt = null,
        array $extraParams = [],
    ): array {
        $activity = new ReflectionClass(RequestPeopleApprovalActivity::class)->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($activity, 'requestApproval');
        $params = $attempt !== null ? ['attempt' => $attempt, ...$extraParams] : $extraParams;

        return $method->invoke($activity, $entity, $app, $company, $params);
    }

    private function attempt(
        Apps $app,
        $company,
        Lead $lead,
        array $request
    ): LeadAttempt {
        return LeadAttempt::create([
            'apps_id' => $app->getId(),
            'companies_id' => $company->getId(),
            'leads_id' => $lead->getId(),
            'header' => [],
            'request' => $request,
            'ip' => '127.0.0.1',
            'source' => 'test',
            'public_key' => 'test',
            'processed' => 1,
        ]);
    }

    private function seedSyncPolicies(Apps $app, $company): void
    {
        $systemModule = SystemModulesRepository::getByModelName(People::class, $app);

        foreach (PeopleSalesforceSyncApprovalTypeEnum::cases() as $approvalType) {
            ApprovalPolicy::firstOrCreate([
                'apps_id' => $app->getId(),
                'companies_id' => $company->getId(),
                'system_modules_id' => $systemModule->getId(),
                'approval_type' => $approvalType->value,
            ], [
                'steps' => [['step' => 1, 'resolver' => 'company_owner', 'config' => [], 'required_approvals' => 1]],
                'trigger' => ApprovalTriggerEnum::MANUAL,
                'reject_policy' => 'any',
                'notify' => 'all',
            ]);
        }
    }
}
