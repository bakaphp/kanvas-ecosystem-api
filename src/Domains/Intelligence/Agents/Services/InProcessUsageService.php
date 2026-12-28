<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Kanvas\Intelligence\Agents\Helpers\ConversationUsageSqlHelper;

/**
 * Priced usage of the agents that run inside Kanvas, read from the turns themselves: the nightly rollup of
 * the same data lags a day.
 */
class InProcessUsageService
{
    public function __construct(
        private readonly ModelPricingCalculator $calculator,
    ) {
    }

    /**
     * One row per agent and model, `cost` added.
     *
     * @param list<int>|null $agentIds
     *
     * @return Collection<int, object>
     */
    public function between(
        Carbon $from,
        Carbon $before,
        ?int $appId = null,
        ?array $agentIds = null
    ): Collection {
        $rows = DB::connection('intelligence')
            ->table('agent_conversation_messages as m')
            ->join('agent_conversations as c', 'c.id', '=', 'm.conversation_id')
            ->leftJoin('agents as a', 'a.id', '=', 'c.agent_id')
            ->where('m.created_at', '>=', $from)
            ->where('m.created_at', '<', $before)
            ->when($appId !== null, fn ($query) => $query->where('c.apps_id', $appId))
            // A stored message touches its conversation, so this reads the agents' recent conversations by index.
            ->when(
                $agentIds !== null,
                fn ($query) => $query->whereIn('c.agent_id', $agentIds)->where('c.updated_at', '>=', $from)
            )
            ->groupBy('c.apps_id', 'c.agent_id', 'a.name', 'a.companies_id', 'c.companies_id', 'model')
            ->selectRaw('c.apps_id, c.agent_id, a.name as agent_name, COALESCE(a.companies_id, c.companies_id) as companies_id')
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(m.`usage`, '$.model')) as model")
            ->selectRaw('COUNT(*) as turns')
            ->selectRaw('COUNT(DISTINCT c.id) as sessions')
            ->selectRaw(ConversationUsageSqlHelper::inputTokens() . ' as input_tokens')
            ->selectRaw(ConversationUsageSqlHelper::outputTokens() . ' as output_tokens')
            ->selectRaw(ConversationUsageSqlHelper::cacheReadTokens() . ' as cache_read')
            ->selectRaw(ConversationUsageSqlHelper::cacheWriteTokens() . ' as cache_write')
            ->get();

        return $rows->each(function (object $row) use ($before): void {
            $row->cost = $row->model === null ? 0.0 : $this->calculator->costFor(
                provider: ModelPricingCalculator::inferProvider((string) $row->model),
                model: (string) $row->model,
                inputTokens: (int) $row->input_tokens,
                outputTokens: (int) $row->output_tokens,
                cacheReadTokens: (int) $row->cache_read,
                cacheWriteTokens: (int) $row->cache_write,
                on: $before->copy()->subSecond(),
            );
        });
    }
}
