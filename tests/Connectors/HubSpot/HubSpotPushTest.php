<?php

declare(strict_types=1);

namespace Tests\Connectors\HubSpot;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Kanvas\Connectors\HubSpot\Actions\PushContactAction;
use Kanvas\Connectors\HubSpot\Actions\PushDealAction;
use Kanvas\Connectors\HubSpot\Actions\UpdateHubSpotConnectionAction;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Connectors\HubSpot\Enums\ConnectionConfigEnum;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Connectors\HubSpot\Exceptions\HubSpotApiException;
use Kanvas\Connectors\HubSpot\Exceptions\HubSpotNotSyncableException;
use Kanvas\Connectors\HubSpot\Jobs\ArchiveHubSpotRecordJob;
use Kanvas\Connectors\HubSpot\Support\HubSpotLink;
use Kanvas\Connectors\HubSpot\Support\HubSpotPipelines;
use Kanvas\Connectors\HubSpot\Support\HubSpotRetries;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Pipelines\Models\Pipeline;
use Kanvas\Guild\Pipelines\Models\PipelineStage;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Connectors\HubSpot\Concerns\ConnectsHubSpot;
use Tests\TestCase;

#[Group('serial')]
final class HubSpotPushTest extends TestCase
{
    use ConnectsHubSpot;
    use DatabaseTransactions;

    private const int HUB = 4242;

    protected $connectionsToTransact = [null, 'workflow', 'inventory', 'crm', 'social'];

    private IntegrationsCompany $row;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHubSpot();
        $this->row = $this->connectHubSpot(self::HUB);
    }

    protected function tearDown(): void
    {
        $this->tearDownHubSpot();
        parent::tearDown();
    }

    public function test_a_new_lead_becomes_a_deal_in_its_linked_stage_with_its_person_as_contact(): void
    {
        $lead = $this->lead(title: 'Corolla for Ana');
        $this->fakeCreates();

        $result = new PushDealAction($lead, $this->row)->execute();
        $lead->refresh();

        $this->assertSame('901', $result['created']);
        $deal = $this->sentTo('POST', '/crm/v3/objects/deals');
        $this->assertSame('Corolla for Ana', $deal['properties']['dealname']);
        $this->assertSame('default', $deal['properties']['pipeline']);
        $this->assertSame('appointmentscheduled', $deal['properties']['dealstage']);
        $this->assertSame([['to' => ['id' => '501'], 'types' => [['associationCategory' => 'HUBSPOT_DEFINED', 'associationTypeId' => 3]]]], $deal['associations']);

        $upsert = $this->sentTo('POST', '/crm/v3/objects/contacts/batch/upsert');
        $this->assertSame('email', $upsert['inputs'][0]['idProperty']);
        $this->assertSame('ana@example.test', $upsert['inputs'][0]['id']);

        $this->assertSame('901', $this->links()->objectId($lead, CustomFieldEnum::DEAL_ID));
        $this->assertSame('appointmentscheduled', HubSpotPipelines::linkOf(PipelineStage::getById($lead->pipeline_stage_id), self::HUB)['stage_id']);
    }

    public function test_a_push_sends_only_what_changed(): void
    {
        $lead = $this->lead();
        $this->fakeCreates();
        new PushDealAction($lead, $this->row)->execute();

        $this->fakeUpdates();
        new PushDealAction($lead->refresh(), $this->row)->execute();
        Http::assertNothingSent();

        $lead->description = 'Wants a test drive on Saturday';
        $lead->saveOrFail();
        new PushDealAction($lead, $this->row)->execute();

        $this->assertSame(['properties' => ['description' => 'Wants a test drive on Saturday']], $this->sentTo('PATCH', '/crm/v3/objects/deals/901'));
    }

    public function test_a_deal_deleted_in_hubspot_keeps_its_link_and_is_never_recreated(): void
    {
        $lead = $this->lead();
        $this->fakeCreates();
        new PushDealAction($lead, $this->row)->execute();

        $this->fakeHubSpot(['PATCH /crm/v3/objects/deals/*' => fn () => Http::response(['message' => 'Object not found'], 404)]);
        $lead->refresh()->description = 'Changed after the deal was deleted';
        $lead->saveOrFail();
        $result = new PushDealAction($lead, $this->row)->execute();

        $this->assertArrayHasKey('skipped', $result);
        $this->assertTrue(HubSpotLink::isDeleted($lead, CustomFieldEnum::DEAL_ID));
        $this->assertSame('901', $this->links()->objectId($lead, CustomFieldEnum::DEAL_ID));

        $this->fakeUpdates();
        new PushDealAction($lead, $this->row)->execute();
        Http::assertNothingSent();
    }

    public function test_setting_the_won_status_moves_the_lead_to_the_closed_won_stage_on_both_sides(): void
    {
        $lead = $this->lead();
        $this->fakeCreates();
        new PushDealAction($lead, $this->row)->execute();

        $this->fakeUpdates();
        $lead->refresh()->leads_status_id = (int) $this->company->get(ConfigurationEnum::STATUS_MAP->value)['won'];
        $lead->saveOrFail();
        new PushDealAction($lead, $this->row)->execute();

        $this->assertSame('closedwon', $this->sentTo('PATCH', '/crm/v3/objects/deals/901')['properties']['dealstage']);
        $this->assertSame('closedwon', HubSpotPipelines::linkOf(PipelineStage::getById($lead->refresh()->pipeline_stage_id), self::HUB)['stage_id']);
    }

    public function test_a_lead_in_a_pipeline_hubspot_refused_stays_in_kanvas(): void
    {
        $pipeline = Pipeline::query()
            ->whereKeyNot((int) $this->row->config['default_pipeline'])
            ->fromApp($this->kanvasApp)
            ->fromCompany($this->company)
            ->where('is_deleted', 0)
            ->firstOrFail();
        $stage = PipelineStage::query()->where('pipelines_id', $pipeline->getId())->where('is_deleted', 0)->firstOrFail();
        $lead = $this->lead();
        $lead->pipeline_id = $pipeline->getId();
        $lead->pipeline_stage_id = $stage->getId();
        $lead->saveOrFail();
        $this->fakeCreates();

        $this->expectException(HubSpotNotSyncableException::class);
        $this->expectExceptionMessage('Your plan has no room for more pipelines. The lead stays in Kanvas.');

        new PushDealAction($lead, $this->row)->execute();
    }

    public function test_deleting_a_lead_in_kanvas_deletes_its_deal_in_hubspot(): void
    {
        $lead = $this->lead();
        $this->fakeCreates();
        new PushDealAction($lead, $this->row)->execute();
        Queue::fake([ArchiveHubSpotRecordJob::class]);

        $this->graphQL('mutation($id: ID!) { deleteLead(id: $id) }', ['id' => $lead->getId()])
            ->assertJson(['data' => ['deleteLead' => true]]);

        Queue::assertPushed(ArchiveHubSpotRecordJob::class, fn (ArchiveHubSpotRecordJob $job): bool => $job->objectType === 'deals' && $job->objectId === '901');
    }

    public function test_the_archive_job_deletes_the_deal_and_shrugs_at_one_already_gone(): void
    {
        $this->fakeHubSpot(['DELETE /crm/v3/objects/deals/*' => fn () => Http::response(['message' => 'Object not found'], 404)]);

        $this->archive('901')->handle();

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/crm/v3/objects/deals/901'));
    }

    public function test_an_archive_queued_before_the_company_connected_another_account_deletes_nothing(): void
    {
        $job = $this->archive('901');
        new UpdateHubSpotConnectionAction($this->row, [ConnectionConfigEnum::HUB_ID->value => 5555])->execute();
        $this->fakeHubSpot(['DELETE /crm/v3/objects/deals/*' => fn () => Http::response(null, 204)]);

        $job->handle();

        Http::assertNothingSent();
    }

    public function test_an_archive_out_of_tries_waits_for_the_next_catch_up(): void
    {
        $this->archive('901')->failed(new RuntimeException('HubSpot was down'));

        $retries = new HubSpotRetries($this->row, self::HUB)->take();

        $this->assertSame([['archive' => 'deals', 'id' => '901', 'hub' => self::HUB]], $retries);
        $this->assertSame([], new HubSpotRetries($this->row, self::HUB)->take());
    }

    public function test_a_create_is_not_retried_after_a_server_error_but_a_search_is(): void
    {
        Sleep::fake();
        $searches = 0;
        $this->fakeHubSpot([
            'POST /crm/v3/objects/deals/search' => function () use (&$searches) {
                return ++$searches === 1
                    ? Http::response(['message' => 'unavailable'], 502)
                    : Http::response(['results' => []]);
            },
            'POST /crm/v3/objects/deals' => fn () => Http::response(['message' => 'unavailable'], 502),
        ]);
        $client = $this->hubSpotConnection()->client;

        $this->assertSame(['results' => []], $client->post('/crm/v3/objects/deals/search', [], idempotent: true));

        try {
            $client->post('/crm/v3/objects/deals', ['properties' => ['dealname' => 'Once']]);
            $this->fail('A failed create must not be retried into a duplicate.');
        } catch (HubSpotApiException $e) {
            $this->assertSame(502, $e->status);
        }

        $this->assertSame(2, $searches);
        $this->assertCount(1, Http::recorded(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/crm/v3/objects/deals')));
    }

    public function test_a_person_with_no_email_is_created_and_a_changed_name_is_patched(): void
    {
        $people = People::factory()->withAppId($this->kanvasApp->getId())->withCompanyId($this->company->getId())->create([
            'firstname' => 'Luis',
            'lastname' => 'Perez',
        ]);
        $this->fakeHubSpot(['POST /crm/v3/objects/contacts' => fn () => Http::response(['id' => '777'])]);
        $client = $this->hubSpotConnection()->client;

        $this->assertSame('777', new PushContactAction($people, $client)->execute());
        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/crm/v3/objects/contacts')
            && $request['properties'] === ['firstname' => 'Luis', 'lastname' => 'Perez']);

        $this->fakeUpdates();
        $people->refresh()->firstname = 'Luis Alberto';
        $people->saveOrFail();
        new PushContactAction($people, $client)->execute();

        $this->assertSame(['properties' => ['firstname' => 'Luis Alberto']], $this->sentTo('PATCH', '/crm/v3/objects/contacts/777'));
    }

    private function lead(string $title = 'Deal for Ana'): Lead
    {
        $people = People::factory()->withAppId($this->kanvasApp->getId())->withCompanyId($this->company->getId())->create([
            'firstname' => 'Ana',
            'lastname' => 'Lopez',
        ]);
        $people->addEmail('ana@example.test');

        $entryStage = HubSpotPipelines::entryStage($this->row, self::HUB);

        return Lead::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->withPeopleId($people->getId())
            ->create([
                'title' => $title,
                'description' => '',
                'pipeline_id' => $entryStage->pipelines_id,
                'pipeline_stage_id' => $entryStage->getId(),
                'leads_owner_id' => 0,
            ]);
    }

    private function archive(string $dealId): ArchiveHubSpotRecordJob
    {
        return new ArchiveHubSpotRecordJob(
            $this->row,
            $this->kanvasApp,
            self::HUB,
            'deals',
            $dealId
        );
    }

    private function fakeCreates(): void
    {
        $this->fakeHubSpot([
            'POST /crm/v3/objects/contacts/batch/upsert' => fn () => Http::response(['results' => [['id' => '501']]]),
            'POST /crm/v3/objects/deals' => fn () => Http::response(['id' => '901']),
        ]);
    }

    private function fakeUpdates(): void
    {
        $this->fakeHubSpot([
            'PATCH /crm/v3/objects/*' => fn () => Http::response(['id' => 'ok']),
            'PUT /crm/v4/objects/*' => fn () => Http::response([]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function sentTo(string $method, string $path): array
    {
        $match = Http::recorded(fn (HttpRequest $request): bool => $request->method() === $method
            && parse_url($request->url(), PHP_URL_PATH) === $path)->first();

        $this->assertNotNull($match, "Nothing was sent to {$method} {$path}");

        return $match[0]->data();
    }
}
