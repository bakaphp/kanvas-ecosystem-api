<?php

declare(strict_types=1);

namespace Tests\Connectors\HubSpot;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Connectors\HubSpot\Enums\ConnectionConfigEnum;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Connectors\HubSpot\Support\HubSpotPipelines;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Guild\Pipelines\Models\Pipeline;
use Kanvas\Guild\Pipelines\Models\PipelineStage;
use PHPUnit\Framework\Attributes\Group;
use Tests\Connectors\HubSpot\Concerns\ConnectsHubSpot;
use Tests\TestCase;

#[Group('serial')]
final class HubSpotPipelinesTest extends TestCase
{
    use ConnectsHubSpot;
    use DatabaseTransactions;

    private const int HUB = 4242;

    protected $connectionsToTransact = [null, 'workflow', 'inventory', 'crm', 'social'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHubSpot();
    }

    protected function tearDown(): void
    {
        $this->tearDownHubSpot();
        parent::tearDown();
    }

    public function test_hubspot_pipelines_are_copied_into_kanvas_with_their_closed_stages(): void
    {
        $row = $this->connectHubSpot(self::HUB);
        $pipeline = Pipeline::getById((int) $row->config[ConnectionConfigEnum::DEFAULT_PIPELINE->value]);

        $this->assertSame('default', $this->links()->objectId($pipeline, CustomFieldEnum::PIPELINE_ID));
        $links = HubSpotPipelines::stagesOf($pipeline)
            ->map(fn (PipelineStage $stage): ?array => HubSpotPipelines::linkOf($stage, self::HUB))
            ->filter()
            ->keyBy('stage_id');

        $this->assertFalse($links['appointmentscheduled']['closed']);
        $this->assertTrue($links['closedwon']['closed']);
        $this->assertSame(1.0, $links['closedwon']['probability']);
        $this->assertSame(0.0, $links['closedlost']['probability']);
        $this->assertSame('appointmentscheduled', HubSpotPipelines::linkOf(HubSpotPipelines::entryStage($row, self::HUB), self::HUB)['stage_id']);
    }

    public function test_a_kanvas_pipeline_hubspot_refuses_is_kept_unlinked_with_the_reason(): void
    {
        $row = $this->connectHubSpot(self::HUB);
        $unlinked = HubSpotPipelines::unlinked($row);

        $this->assertNotEmpty($unlinked);
        $this->assertStringContainsString('Your plan has no room for more pipelines', reset($unlinked));

        $saved = $this->saveHubSpot();

        $this->assertSame('synced', $saved['sync_state']);
        $this->assertNotEmpty($saved['sync_issues']);
        $this->assertStringContainsString('(Your plan has no room for more pipelines). Its leads stay in Kanvas', $saved['sync_issues'][0]);
    }

    public function test_a_kanvas_pipeline_hubspot_accepts_is_created_there_with_closed_won_and_lost_added(): void
    {
        $created = [];
        $row = $this->connectHubSpot(self::HUB, [
            'POST /crm/v3/pipelines/deals' => function (HttpRequest $request) use (&$created) {
                $created[] = $request->data();
                $id = 'kanvas-' . count($created);

                return Http::response([
                    'id' => $id,
                    'stages' => array_map(fn (array $stage): array => [
                        'id' => $id . '-' . $stage['displayOrder'],
                        'label' => $stage['label'],
                        'metadata' => $stage['metadata'],
                    ], $request->data()['stages']),
                ]);
            },
        ]);

        $this->assertSame([], HubSpotPipelines::unlinked($row));
        $this->assertSame([], $row->getSyncIssues());
        $this->assertNotEmpty($created);

        $labels = array_column($created[0]['stages'], 'label');
        $probabilities = array_column(array_column($created[0]['stages'], 'metadata'), 'probability', null);
        $this->assertContains('Closed won', $labels);
        $this->assertContains('Closed lost', $labels);
        $this->assertSame('1.0', $created[0]['stages'][array_search('Closed won', $labels, true)]['metadata']['probability']);
        $this->assertSame('0.0', $created[0]['stages'][array_search('Closed lost', $labels, true)]['metadata']['probability']);
        $this->assertCount(count($labels), $probabilities);

        $pipeline = Pipeline::query()
            ->fromApp($this->kanvasApp)
            ->fromCompany($this->company)
            ->where('name', $created[0]['label'])
            ->where('is_deleted', 0)
            ->firstOrFail();
        $this->assertSame('kanvas-1', $this->links()->objectId($pipeline, CustomFieldEnum::PIPELINE_ID));
        $this->assertTrue(HubSpotPipelines::stagesOf($pipeline)->every(fn (PipelineStage $stage): bool => HubSpotPipelines::linkOf($stage, self::HUB) !== null));
    }

    public function test_the_sync_owns_a_closed_won_and_a_closed_lost_status(): void
    {
        $this->connectHubSpot(self::HUB);
        $map = (array) $this->company->get(ConfigurationEnum::STATUS_MAP->value);

        $won = LeadStatus::query()->whereKey((int) $map['won'])->firstOrFail();
        $lost = LeadStatus::query()->whereKey((int) $map['lost'])->firstOrFail();

        $this->assertSame('won', strtolower($won->name));
        $this->assertSame('lost', strtolower($lost->name));
        $this->assertFalse(LeadStatus::isOpenId($won->getId(), $this->company));
        $this->assertFalse(LeadStatus::isOpenId($lost->getId(), $this->company));
    }
}
