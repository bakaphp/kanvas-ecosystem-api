<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Actions;

use Illuminate\Support\Collection;
use Kanvas\Connectors\HubSpot\Enums\ConnectionConfigEnum;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Connectors\HubSpot\Exceptions\HubSpotApiException;
use Kanvas\Connectors\HubSpot\Support\HubSpotClient;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Connectors\HubSpot\Support\HubSpotLink;
use Kanvas\Connectors\HubSpot\Support\HubSpotPipelines;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Pipelines\Actions\CreatePipelineAction;
use Kanvas\Guild\Pipelines\Actions\UpsertPipelineStageAction;
use Kanvas\Guild\Pipelines\DataTransferObject\Pipeline as PipelineData;
use Kanvas\Guild\Pipelines\DataTransferObject\PipelineStage as PipelineStageData;
use Kanvas\Guild\Pipelines\Models\Pipeline;
use Kanvas\Guild\Pipelines\Models\PipelineStage;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;

/**
 * Makes every pipeline exist on both sides with the same stages, so a synced lead never has its stage
 * guessed:
 *
 * - each HubSpot deal pipeline is copied into Kanvas (or linked to the Kanvas pipeline of the same
 *   name), stage by stage;
 * - each Kanvas lead pipeline HubSpot doesn't have is created there, with "Closed won" / "Closed lost"
 *   stages added on both sides when it has none, because HubSpot keeps won and lost on the stage;
 * - a pipeline HubSpot refuses (Free allows no extra pipelines, paid plans share one pool) is kept as
 *   `unlinked` with HubSpot's reason. Its leads stay in Kanvas; what to do with it is the customer's call.
 */
final class LinkHubSpotPipelinesAction
{
    private const string DEFAULT_HUBSPOT_PIPELINE = 'default';

    private const string CLOSED_WON = 'Closed won';

    private const string CLOSED_LOST = 'Closed lost';

    private HubSpotClient $client;

    public function __construct(
        private readonly HubSpotConnection $connection,
    ) {
        $this->client = $connection->client;
    }

    public function execute(): IntegrationsCompany
    {
        $kanvasPipelines = $this->kanvasPipelines();
        $linkedIds = [];
        $defaultPipelineId = null;

        foreach ($this->hubspotPipelines() as $hubspotPipeline) {
            $pipeline = $this->counterpartOf($hubspotPipeline, $kanvasPipelines);
            $this->client->links()->set($pipeline, CustomFieldEnum::PIPELINE_ID, (string) $hubspotPipeline['id']);
            $this->linkStages($pipeline, $hubspotPipeline);

            $linkedIds[] = $pipeline->getId();

            if ($hubspotPipeline['id'] === self::DEFAULT_HUBSPOT_PIPELINE || $defaultPipelineId === null) {
                $defaultPipelineId = $pipeline->getId();
            }
        }

        $unlinked = [];
        $issues = [];

        $notInHubSpot = $kanvasPipelines->reject(
            fn (Pipeline $pipeline): bool => in_array($pipeline->getId(), $linkedIds, true)
        );

        foreach ($notInHubSpot as $pipeline) {
            try {
                $this->createInHubSpot($pipeline);
            } catch (HubSpotApiException $e) {
                $unlinked[(string) $pipeline->getId()] = $e->getMessage();
                $issues[] = sprintf(
                    'HubSpot refused the pipeline "%s" (%s). Its leads stay in Kanvas until it fits in HubSpot.',
                    $pipeline->name,
                    (string) ($e->body['message'] ?? 'no reason given')
                );
            }
        }

        return new UpdateHubSpotConnectionAction($this->connection->integrationCompany, [
            ConnectionConfigEnum::DEFAULT_PIPELINE->value => $defaultPipelineId,
            ConnectionConfigEnum::UNLINKED_PIPELINES->value => $unlinked,
            ConnectionConfigEnum::SYNC_ISSUES->value => $issues,
        ])->execute();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function hubspotPipelines(): array
    {
        $pipelines = array_values((array) ($this->client->get('/crm/v3/pipelines/deals')['results'] ?? []));
        usort(
            $pipelines,
            fn (array $a, array $b): int => (int) ($a['displayOrder'] ?? 0) <=> (int) ($b['displayOrder'] ?? 0)
        );

        return $pipelines;
    }

    /**
     * @return Collection<int, Pipeline>
     */
    private function kanvasPipelines(): Collection
    {
        return Pipeline::query()
            ->fromApp($this->connection->app)
            ->fromCompany($this->client->company)
            ->where('system_modules_id', $this->leadModule()->getId())
            ->notDeleted()
            ->orderBy('weight')
            ->orderBy('id')
            ->get();
    }

    /**
     * Already linked, else the Kanvas pipeline of the same name (the same sales process on both
     * sides), else a new one.
     *
     * @param array<string, mixed> $hubspotPipeline
     * @param Collection<int, Pipeline> $kanvasPipelines
     */
    private function counterpartOf(array $hubspotPipeline, Collection $kanvasPipelines): Pipeline
    {
        $linked = $this->client->links()->find(
            Pipeline::class,
            CustomFieldEnum::PIPELINE_ID,
            (string) $hubspotPipeline['id']
        );

        if ($linked instanceof Pipeline && HubSpotLink::isLive($linked)) {
            return $linked;
        }

        $label = (string) ($hubspotPipeline['label'] ?? 'HubSpot pipeline');
        $named = $kanvasPipelines->first(fn (Pipeline $pipeline): bool => strcasecmp($pipeline->name, $label) === 0);

        if ($named instanceof Pipeline) {
            return $named;
        }

        return new CreatePipelineAction(
            new PipelineData(
                branch: $this->client->company->defaultBranch,
                user: $this->connection->user,
                systemModule: $this->leadModule(),
                name: $label,
                weight: (int) ($hubspotPipeline['displayOrder'] ?? 0),
            )
        )->execute();
    }

    /**
     * HubSpot's stages are linked to the Kanvas stage already linked, else the one of the same name,
     * else a new one. Kanvas stages HubSpot lacks are added to HubSpot. Nothing is removed on either side.
     *
     * @param array<string, mixed> $hubspotPipeline
     */
    private function linkStages(Pipeline $pipeline, array $hubspotPipeline): void
    {
        $stages = HubSpotPipelines::stagesOf($pipeline);
        $linkedIds = [];

        foreach ((array) ($hubspotPipeline['stages'] ?? []) as $hubspotStage) {
            $stageId = (string) $hubspotStage['id'];
            $label = (string) $hubspotStage['label'];

            $stage = $stages->first(fn (PipelineStage $stage): bool => $this->linkedStageId($stage) === $stageId)
                ?? $stages->first(fn (PipelineStage $stage): bool => strcasecmp($stage->name, $label) === 0)
                ?? new UpsertPipelineStageAction(
                    new PipelineStageData(
                        pipeline: $pipeline,
                        name: $label,
                        weight: (int) ($hubspotStage['displayOrder'] ?? 0),
                    )
                )->execute();

            HubSpotPipelines::link($stage, $this->stageLink((string) $hubspotPipeline['id'], $hubspotStage));
            $linkedIds[] = $stage->getId();
        }

        $notInHubSpot = $stages->reject(fn (PipelineStage $stage): bool => in_array($stage->getId(), $linkedIds, true));
        $stagesPath = '/crm/v3/pipelines/deals/' . rawurlencode((string) $hubspotPipeline['id']) . '/stages';

        foreach ($notInHubSpot as $stage) {
            try {
                $created = $this->client->post($stagesPath, [
                    'label' => $stage->name,
                    'displayOrder' => (int) $stage->weight,
                    'metadata' => ['probability' => '0.5'],
                ]);
                HubSpotPipelines::link($stage, $this->stageLink((string) $hubspotPipeline['id'], $created));
            } catch (HubSpotApiException $e) {
                // The stage stays Kanvas-only: a lead in it fails its push with the reason.
                report($e);
            }
        }
    }

    private function createInHubSpot(Pipeline $pipeline): void
    {
        $stages = $this->withClosedStages($pipeline);
        $open = $stages->reject(fn (PipelineStage $stage): bool => $this->isClosedName($stage->name))->values();

        $created = $this->client->post('/crm/v3/pipelines/deals', [
            'label' => $pipeline->name,
            'displayOrder' => (int) $pipeline->weight,
            'stages' => $stages->values()->map(fn (PipelineStage $stage, int $index): array => [
                'label' => $stage->name,
                'displayOrder' => $index,
                'metadata' => ['probability' => $this->probabilityOf($stage, $open)],
            ])->all(),
        ]);

        $this->client->links()->set($pipeline, CustomFieldEnum::PIPELINE_ID, (string) $created['id']);

        foreach ((array) ($created['stages'] ?? []) as $hubspotStage) {
            $stage = $stages->first(
                fn (PipelineStage $stage): bool => strcasecmp($stage->name, (string) $hubspotStage['label']) === 0
            );

            if ($stage instanceof PipelineStage) {
                HubSpotPipelines::link($stage, $this->stageLink((string) $created['id'], $hubspotStage));
            }
        }
    }

    /**
     * @return Collection<int, PipelineStage>
     */
    private function withClosedStages(Pipeline $pipeline): Collection
    {
        $stages = HubSpotPipelines::stagesOf($pipeline);

        foreach ([self::CLOSED_WON, self::CLOSED_LOST] as $name) {
            if ($stages->contains(fn (PipelineStage $stage): bool => strcasecmp($stage->name, $name) === 0)) {
                continue;
            }

            new UpsertPipelineStageAction(new PipelineStageData(pipeline: $pipeline, name: $name))->execute();
        }

        return HubSpotPipelines::stagesOf($pipeline);
    }

    /**
     * HubSpot requires a probability on every deal stage: 1.0 and 0.0 make a stage closed won and
     * closed lost, and open stages are spread evenly between them in their order.
     *
     * @param Collection<int, PipelineStage> $open
     */
    private function probabilityOf(PipelineStage $stage, Collection $open): string
    {
        if (strcasecmp($stage->name, self::CLOSED_WON) === 0) {
            return '1.0';
        }

        if (strcasecmp($stage->name, self::CLOSED_LOST) === 0) {
            return '0.0';
        }

        $position = $open->search(fn (PipelineStage $candidate): bool => $candidate->getId() === $stage->getId());

        return sprintf('%.2f', (((int) $position) + 1) / ($open->count() + 1));
    }

    private function isClosedName(string $name): bool
    {
        return strcasecmp($name, self::CLOSED_WON) === 0 || strcasecmp($name, self::CLOSED_LOST) === 0;
    }

    /**
     * @param array<string, mixed> $hubspotStage
     * @return array{hub_id: int, pipeline_id: string, stage_id: string, closed: bool, probability: float}
     */
    private function stageLink(string $pipelineId, array $hubspotStage): array
    {
        $metadata = (array) ($hubspotStage['metadata'] ?? []);
        $probability = (float) ($metadata['probability'] ?? 0.5);
        $closed = isset($metadata['isClosed'])
            ? filter_var($metadata['isClosed'], FILTER_VALIDATE_BOOLEAN)
            : ($probability >= 1.0 || $probability <= 0.0);

        return [
            'hub_id' => $this->client->hubId,
            'pipeline_id' => $pipelineId,
            'stage_id' => (string) ($hubspotStage['id'] ?? $hubspotStage['stageId'] ?? ''),
            'closed' => $closed,
            'probability' => $probability,
        ];
    }

    private function linkedStageId(PipelineStage $stage): ?string
    {
        return HubSpotPipelines::linkOf($stage, $this->client->hubId)['stage_id'] ?? null;
    }

    private function leadModule(): SystemModules
    {
        return SystemModulesRepository::getByModelName(Lead::class, $this->connection->app);
    }
}
