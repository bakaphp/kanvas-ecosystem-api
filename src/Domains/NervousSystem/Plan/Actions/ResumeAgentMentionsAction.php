<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Plan\Actions;

use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\AgentConversationBudget;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\NervousSystem\Plan\Models\Plan;

/**
 * Gives the agents on a plan, and on its project's board, their mentions back. Bounded while nothing on the
 * plan finishes, or a manager clearing the limit each time would be the endless loop the limit is there for.
 */
final class ResumeAgentMentionsAction
{
    public const int MAX_WITHOUT_PROGRESS = 3;

    private const string EVENT = 'plan.agent_mentions.resumed';

    public function __construct(
        private readonly Plan $plan,
        private readonly Agent $manager,
        private readonly string $reason,
    ) {
    }

    /** False when the plan used up its resumes with nothing finished in between. */
    public function execute(): bool
    {
        $resumed = Event::query()
            ->useWritePdo()
            ->fromApp($this->plan->app)
            ->where('source_entity_type', Plan::class)
            ->where('source_entity_id', $this->plan->getId())
            ->where('event_type', self::EVENT)
            ->where('occurred_at', '>=', $this->plan->limitsCountFrom())
            ->count();

        if ($resumed >= self::MAX_WITHOUT_PROGRESS) {
            return false;
        }

        foreach ([...$this->plan->socialChannels, $this->plan->project?->defaultChannel] as $channel) {
            AgentConversationBudget::reset($channel);
        }

        $this->plan->emitLedgerEvent(
            self::EVENT,
            payload: ['reason' => $this->reason],
            actorType: 'Agent',
            actorId: $this->manager->getId(),
        );

        return true;
    }
}
