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
use Kanvas\Analytics\Reporting\LeadActivity\LeadActivityProvider;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Enums\MessageChannelEnum;
use Kanvas\Users\Models\Users;

/**
 * The Sales AI Performance dashboard. Every query reads the caller's current company only. The
 * overview, its drill-down and the handoffs list read the lead activity table; the attribution and
 * leaderboard detail queries still fold their sources per request.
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
        $company = $this->company();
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
        $company = $this->company();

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

        return [
            'total' => count($handoffs),
            'by_type' => BuildAiOperationsOverviewAction::countBy(array_column($handoffs, 'handoff_type')),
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
     * The actions read settings and hours off the concrete model, not the acting-context interface.
     */
    private function company(): Companies
    {
        return Companies::getById($this->actingContext()->company->getId());
    }

    /**
     * @param array<string, mixed> $args
     */
    private function cohorts(array $args): AiOperationsCohorts
    {
        $ctx = $this->actingContext();
        $company = $this->company();

        if (! $ctx->app->get(LeadActivityProvider::APP_SETTING)) {
            throw new ValidationException('The Sales AI Performance dashboard is not turned on for this app.');
        }

        return new AiOperationsCohorts(
            app: $ctx->app,
            company: $company,
            request: AnalyticsRequest::fromGraphQL($args, $company),
            ownerId: isset($args['users_id']) ? (int) $args['users_id'] : null,
            sourceId: isset($args['source_id']) ? (int) $args['source_id'] : null,
        );
    }
}
