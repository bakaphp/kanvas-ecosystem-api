<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Support;

use Illuminate\Support\Collection;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\HubSpot\Enums\ConnectionConfigEnum;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Guild\Pipelines\Models\Pipeline;
use Kanvas\Guild\Pipelines\Models\PipelineStage;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;

/**
 * Which Kanvas stage is which HubSpot stage. A linked stage carries its HubSpot counterpart in its
 * own config (`hubspot`: account, pipeline, stage, whether it is closed and its probability); a
 * linked pipeline carries the HubSpot pipeline id as a custom field.
 */
final class HubSpotPipelines
{
    public const string STAGE_CONFIG_KEY = 'hubspot';

    /**
     * @return array{hub_id: int, pipeline_id: string, stage_id: string, closed: bool, probability: float}|null
     */
    public static function linkOf(PipelineStage $stage, int $hubId): ?array
    {
        $config = is_array($stage->config) ? $stage->config : [];
        $link = $config[self::STAGE_CONFIG_KEY] ?? null;

        if (! is_array($link) || (int) ($link['hub_id'] ?? 0) !== $hubId) {
            return null;
        }

        // JSON turns 1.0 into 1, so the types are restored on the way out.
        return [
            'hub_id' => $hubId,
            'pipeline_id' => (string) ($link['pipeline_id'] ?? ''),
            'stage_id' => (string) ($link['stage_id'] ?? ''),
            'closed' => (bool) ($link['closed'] ?? false),
            'probability' => (float) ($link['probability'] ?? 0.5),
        ];
    }

    /**
     * @param array{hub_id: int, pipeline_id: string, stage_id: string, closed: bool, probability: float} $link
     */
    public static function link(PipelineStage $stage, array $link): void
    {
        $config = is_array($stage->config) ? $stage->config : [];
        $config[self::STAGE_CONFIG_KEY] = $link;
        $stage->config = $config;
        $stage->saveOrFail();
    }

    public static function stageFor(
        Companies $company,
        int $hubId,
        string $pipelineId,
        string $stageId
    ): ?PipelineStage {
        $pipeline = new HubSpotLink($hubId, $company)->find(Pipeline::class, CustomFieldEnum::PIPELINE_ID, $pipelineId);

        if (! $pipeline instanceof Pipeline || ! HubSpotLink::isLive($pipeline)) {
            return null;
        }

        return self::stagesOf($pipeline)->first(
            fn (PipelineStage $stage): bool => (self::linkOf($stage, $hubId)['stage_id'] ?? null) === $stageId
        );
    }

    /**
     * Where a lead with no stage starts: the first open stage of the pipeline linked to HubSpot's
     * default one.
     */
    public static function entryStage(IntegrationsCompany $integrationCompany, int $hubId): ?PipelineStage
    {
        $pipelineId = (int) ($integrationCompany->config[ConnectionConfigEnum::DEFAULT_PIPELINE->value] ?? 0);
        $pipeline = $pipelineId === 0 ? null : Pipeline::query()->whereKey($pipelineId)->notDeleted()->first();

        if (! $pipeline instanceof Pipeline) {
            return null;
        }

        return self::stagesOf($pipeline)->first(
            fn (PipelineStage $stage): bool => (self::linkOf($stage, $hubId)['closed'] ?? true) === false
        );
    }

    /**
     * The pipeline's closed stage for won (probability 1) or lost (probability 0).
     */
    public static function closedStage(Pipeline $pipeline, int $hubId, bool $won): ?PipelineStage
    {
        return self::stagesOf($pipeline)->first(function (PipelineStage $stage) use ($hubId, $won): bool {
            $link = self::linkOf($stage, $hubId);

            if ($link === null || ! $link['closed']) {
                return false;
            }

            return $won ? $link['probability'] >= 1.0 : $link['probability'] <= 0.0;
        });
    }

    /**
     * @return array<string, string> Kanvas pipeline id => why HubSpot refused it
     */
    public static function unlinked(IntegrationsCompany $integrationCompany): array
    {
        $unlinked = $integrationCompany->config[ConnectionConfigEnum::UNLINKED_PIPELINES->value] ?? [];

        return is_array($unlinked) ? $unlinked : [];
    }

    /**
     * @return Collection<int, PipelineStage>
     */
    public static function stagesOf(Pipeline $pipeline): Collection
    {
        return PipelineStage::query()
            ->where('pipelines_id', $pipeline->getId())
            ->notDeleted()
            ->orderBy('weight')
            ->orderBy('id')
            ->get();
    }
}
