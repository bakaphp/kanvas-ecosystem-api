<?php

declare(strict_types=1);

namespace App\GraphQL\Analytics\Queries;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Analytics\Actions\BuildAiOperationsConversationsAction;
use Kanvas\Analytics\Actions\BuildAiOperationsOverviewAction;
use Kanvas\Analytics\Actions\BuildAssistedSalesAttributionAction;
use Kanvas\Analytics\Actions\BuildEngagementLeaderboardAction;
use Kanvas\Analytics\AiOperations\AiOperationsCohorts;
use Kanvas\Analytics\DataTransferObject\AnalyticsRequest;
use Kanvas\Analytics\Enums\AiOperationsMetricEnum;
use Kanvas\Analytics\Enums\AiOperationsSegmentEnum;
use Kanvas\Analytics\Enums\AttributionPopulationEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Enums\MessageChannelEnum;
use Kanvas\Users\Models\Users;

/**
 * The Sales AI Performance dashboard. Every query reads the caller's current company only.
 */
class AiOperationsQuery
{
    use ResolvesActingContext;

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function attribution(mixed $root, array $args): array
    {
        $ctx = $this->actingContext();
        $company = Companies::getById($ctx->company->getId());
        $perPage = max(1, min(100, (int) ($args['first'] ?? 25)));

        $result = new BuildAssistedSalesAttributionAction(
            app: $ctx->app,
            company: $company,
            request: AnalyticsRequest::fromGraphQL($args, $company),
            population: AttributionPopulationEnum::from(strtolower((string) ($args['population'] ?? 'SOLD'))),
            leadTypeIds: array_map('intval', $args['lead_type_ids'] ?? []),
            withTypeBreakdown: true,
            rowsPerPage: $perPage,
            rowsPage: (int) ($args['page'] ?? 1),
        )->execute();

        $leads = Lead::query()
            ->whereIn('id', array_column($result['lead_rows'], 'lead_id') ?: [0])
            ->get()
            ->keyBy('id');

        $result['population'] = strtoupper($result['population']);
        $result['lead_rows'] = array_values(array_filter(array_map(
            static fn (array $row): ?array => isset($leads[$row['lead_id']])
                ? ['lead' => $leads[$row['lead_id']], ...$row]
                : null,
            $result['lead_rows']
        )));

        return $result;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function leaderboard(mixed $root, array $args): array
    {
        $ctx = $this->actingContext();
        $company = Companies::getById($ctx->company->getId());

        $result = new BuildEngagementLeaderboardAction(
            app: $ctx->app,
            company: $company,
            request: AnalyticsRequest::fromGraphQL($args, $company),
            channel: MessageChannelEnum::from(strtolower((string) ($args['channel'] ?? 'ALL'))),
        )->execute();

        $users = Users::query()
            ->whereIn('id', array_column($result['rows'], 'users_id') ?: [0])
            ->get()
            ->keyBy('id');

        $result['rows'] = array_map(
            static fn (array $row): array => ['user' => $users[$row['users_id']] ?? null, ...$row],
            $result['rows']
        );

        return $result;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function handoffs(mixed $root, array $args): array
    {
        $cohorts = $this->cohorts($args);
        $handoffs = $cohorts->handoffs();

        if (isset($args['handoff_type']) && $args['handoff_type'] !== '') {
            $type = strtolower((string) $args['handoff_type']);
            $handoffs = array_filter($handoffs, static fn (array $row): bool => $row['handoff_type'] === $type);
        }

        uasort($handoffs, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);
        $perPage = max(1, min(100, (int) ($args['first'] ?? 25)));
        $page = array_slice($handoffs, (max(1, (int) ($args['page'] ?? 1)) - 1) * $perPage, $perPage, true);

        $leads = Lead::query()->whereIn('id', array_keys($page) ?: [0])->get()->keyBy('id');
        $assignees = Users::query()
            ->whereIn('id', array_filter(array_column($page, 'assigned_users_id')) ?: [0])
            ->get()
            ->keyBy('id');

        $rows = [];
        foreach ($page as $leadId => $row) {
            $rows[] = [
                'lead' => $leads[$leadId],
                'handoff_type' => $row['handoff_type'],
                'handed_off_at' => $row['at'],
                'notifications_sent' => $row['notifications_sent'],
                'reason' => $row['reason'],
                'summary' => $row['summary'],
                'assigned_to' => $assignees[$row['assigned_users_id']] ?? null,
            ];
        }

        $byType = array_count_values(array_column($handoffs, 'handoff_type'));
        arsort($byType);

        return [
            'total' => count($handoffs),
            'by_type' => array_map(
                static fn (string $key, int $count): array => ['name' => $key, 'key' => $key, 'count' => $count],
                array_keys($byType),
                array_values($byType)
            ),
            'rows' => $rows,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function overview(mixed $root, array $args): array
    {
        return new BuildAiOperationsOverviewAction($this->cohorts($args))->execute();
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function conversations(mixed $root, array $args): array
    {
        return new BuildAiOperationsConversationsAction(
            cohorts: $this->cohorts($args),
            metric: AiOperationsMetricEnum::from((string) $args['metric']),
            segment: isset($args['segment']) ? AiOperationsSegmentEnum::from((string) $args['segment']) : null,
            search: $args['search'] ?? null,
            perPage: (int) ($args['first'] ?? 15),
            page: (int) ($args['page'] ?? 1),
        )->execute();
    }

    /**
     * @param array<string, mixed> $args
     */
    private function cohorts(array $args): AiOperationsCohorts
    {
        $ctx = $this->actingContext();
        $company = Companies::getById($ctx->company->getId());

        return new AiOperationsCohorts(
            app: $ctx->app,
            company: $company,
            request: AnalyticsRequest::fromGraphQL($args, $company),
            ownerId: isset($args['users_id']) ? (int) $args['users_id'] : null,
            sourceId: isset($args['source_id']) ? (int) $args['source_id'] : null,
        );
    }
}
