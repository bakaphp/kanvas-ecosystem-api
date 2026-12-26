<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Project\Actions;

use Baka\Support\Str;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\AgentChannelActivity;
use Kanvas\Intelligence\Agents\Services\AgentConversationBudget;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Support\MentionHandle;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\NervousSystem\Project\Support\ChannelBoard;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Actions\PostChannelMessageAction;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * A mention refused for budget wakes nobody, so the work it was moving stops with nobody told. The project
 * manager hears about it, or a person where there is no manager, once each time the budget runs out.
 */
final class ReportStoppedMentionsAction
{
    private const int EXCERPT_CHARS = 600;

    /** How far back to look for a person to call in. */
    private const int HUMAN_LOOKBACK = 30;

    /**
     * @param list<Agent> $agents
     */
    public function __construct(
        private readonly ?Channel $channel,
        private readonly Message $message,
        private readonly array $agents,
    ) {
    }

    /** False when it was already reported. */
    public function execute(): bool
    {
        if (! AgentConversationBudget::claimStopNotice($this->channel)) {
            return false;
        }

        $board = ChannelBoard::of($this->channel);
        $project = $board instanceof Plan ? $board->project : $board;

        try {
            if ($project?->pmAgent?->is_active) {
                WakeAgentForProjectJob::dispatch(
                    $project,
                    WakeAgentForProjectJob::REASON_MENTIONS_STOPPED,
                    $this->fact($board),
                    factSaysWhatToDo: true,
                );
            } else {
                $this->postNotice($board);
            }
        } catch (Throwable $e) {
            // Nobody was told, so the next refused mention has to be able to try again.
            AgentConversationBudget::releaseStopNotice($this->channel);

            throw $e;
        }

        return true;
    }

    /**
     * No @ on the agents' names: a stop notice is not an ask, and an agent name is not a handle, so writing
     * one would read as a mention that reaches nobody.
     */
    private function postNotice(Plan|Project|null $board): void
    {
        new PostChannelMessageAction(
            channel: $this->channel,
            author: Users::getById((int) $this->message->users_id),
            verb: 'agent',
            content: trim(sprintf(
                '%s %s and I have gone back and forth %d times here without resolving it, so I am '
                    . 'stopping. Reply and we will pick it up again.',
                $this->callForAHuman($board),
                $this->names(),
                AgentConversationBudget::MAX_HOPS,
            )),
            extraPayload: ['from_ia' => true, 'from_me' => true],
            parentId: $this->message->joinAncestors()->last()->getId(),
        )->execute();
    }

    /**
     * `@handle` of the last person who spoke here, else of whoever asked for the plan, or '' for neither.
     * Never the channel's owner: on an agent-created board that is the agent itself. An unmentionable name
     * written with an `@` reads as a notification and sends none, so it is left out.
     */
    private function callForAHuman(Plan|Project|null $board): string
    {
        $recent = $this->channel->messages()
            ->orderByDesc('messages.id')
            ->limit(self::HUMAN_LOOKBACK)
            ->get()
            ->reject(static fn (Message $message): bool => AgentChannelActivity::isAgentAuthored($message));

        foreach ($recent as $message) {
            try {
                // Someone who has since left the company is not a candidate, and `getById` throws for them.
                $person = Users::getById((int) $message->users_id);
            } catch (Throwable) {
                continue;
            }

            $handle = MentionHandle::forUser($person, $this->message->app);

            if ($handle !== null) {
                return '@' . $handle;
            }
        }

        $asker = $board instanceof Plan ? MentionHandle::forUser($board->asker(), $this->message->app) : null;

        return $asker !== null ? '@' . $asker : '';
    }

    private function names(): string
    {
        return implode(', ', array_map(static fn (Agent $agent): string => (string) $agent->name, $this->agents));
    }

    private function fact(Plan|Project $board): string
    {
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
            $this->names(),
            Str::limit($this->message->contentText(), self::EXCERPT_CHARS),
            WakeAgentForProjectJob::NO_UPDATE_SENTINEL,
        );
    }
}
