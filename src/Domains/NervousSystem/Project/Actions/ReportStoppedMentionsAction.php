<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Project\Actions;

use Baka\Support\Str;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\AgentConversationBudget;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\NervousSystem\Project\Support\ChannelBoard;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;

/**
 * A mention refused for budget wakes nobody, so the work it was moving stops with nobody told. The project
 * manager hears about it, once each time the budget runs out.
 */
final class ReportStoppedMentionsAction
{
    private const int EXCERPT_CHARS = 600;

    /**
     * @param list<Agent> $agents
     */
    public function __construct(
        private readonly ?Channel $channel,
        private readonly Message $message,
        private readonly array $agents,
    ) {
    }

    /** False when there is no project manager to tell, or it was already told. */
    public function execute(): bool
    {
        $board = ChannelBoard::of($this->channel);
        $project = $board instanceof Plan ? $board->project : $board;

        if ($project === null
            || ! $project->pmAgent?->is_active
            || ! AgentConversationBudget::claimStopNotice($this->channel)
        ) {
            return false;
        }

        WakeAgentForProjectJob::dispatch(
            $project,
            WakeAgentForProjectJob::REASON_MENTIONS_STOPPED,
            $this->fact($board),
            factSaysWhatToDo: true,
        );

        return true;
    }

    private function fact(Plan|Project $board): string
    {
        $names = implode(', ', array_map(static fn (Agent $agent): string => (string) $agent->name, $this->agents));

        return sprintf(
            '%s reached its limit of %d mentions between agents with nothing finished in between, so this one was '
                . "NOT delivered and %s was not woken:\n%s\n"
                . 'If the work is already moving again, reply %s. Otherwise read the plan and decide. If they were '
                . 'getting somewhere, call resume_agent_mentions and mention the agent again. If they were going in '
                . 'circles, settle it yourself, change the task or reassign it. Tell a person only what you cannot '
                . 'decide.',
            $board instanceof Plan
                ? sprintf('Plan %d ("%s")', $board->getId(), (string) $board->title)
                : 'The project\'s board',
            AgentConversationBudget::MAX_HOPS,
            $names,
            Str::limit($this->message->contentText(), self::EXCERPT_CHARS),
            WakeAgentForProjectJob::NO_UPDATE_SENTINEL,
        );
    }
}
