<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\DailyLearning\Repositories;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentConversation;
use Kanvas\Intelligence\Agents\Models\AgentConversationMessage;
use Kanvas\NervousSystem\DailyLearning\Services\CycleWindowResolverService;

class AgentDayConversationsRepository
{
    /**
     * The agent's conversations with a completed message on that day in the company's own timezone,
     * each with only that day's completed messages loaded: DailyLearningPromptBuilderService::transcript()
     * walks the loaded relation, so a wider load would leak other days into the prompt.
     *
     * @return Collection<int, AgentConversation>
     */
    public static function forDay(Agent $agent, Carbon $day): Collection
    {
        $window = CycleWindowResolverService::resolve($agent->app, $agent->company, $day);
        $completedThatDay = fn ($query) => $query->whereBetween('created_at', [$window['dayStart'], $window['dayEnd']])
            ->where('status', AgentConversationMessage::STATUS_COMPLETED);

        return AgentConversation::query()
            ->where('agent_id', $agent->getId())
            ->where('apps_id', $agent->apps_id)
            ->where('companies_id', $agent->companies_id)
            ->whereHas('messages', $completedThatDay)
            ->with(['messages' => $completedThatDay])
            ->orderBy('created_at')
            ->get();
    }
}
