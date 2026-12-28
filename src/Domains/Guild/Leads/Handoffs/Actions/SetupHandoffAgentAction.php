<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Actions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffStageKindEnum;
use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Kanvas\Guild\Leads\Services\LeadMessageLedgerService;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Classification\ClassifierAgent;
use Kanvas\NervousSystem\Ledger\Actions\SubscribeAgentToEventAction;
use Kanvas\NervousSystem\Ledger\DataTransferObject\EventSubscription as EventSubscriptionData;
use Kanvas\Users\Models\Users;

/**
 * Has a company's handoff agent listen to what it has to judge: every message in or out, and every
 * stage a person moves a handoff to. Subscribing only makes it evaluate; whether its answers open or
 * resolve handoffs is the company's `handoff_agent_opens` and `handoff_agent_resolves`.
 *
 * Follow-up events are left out on purpose: a skipped follow-up is written for every lead on every
 * tick, and the follow-up asks its own agent what is pending.
 */
class SetupHandoffAgentAction
{
    public function __construct(
        protected readonly Agent $agent,
        protected readonly Users $user,
    ) {
    }

    /**
     * @return list<string> the event types the agent now listens to
     *
     * @throws ValidationException
     */
    public function execute(): array
    {
        if (! is_a((string) $this->agent->type?->handler, ClassifierAgent::class, true)) {
            throw new ValidationException('Agent ' . $this->agent->getId() . ' is not a classifier agent.');
        }

        $eventTypes = self::eventTypes();

        foreach ($eventTypes as $eventType) {
            new SubscribeAgentToEventAction(new EventSubscriptionData(
                app: $this->agent->app,
                company: $this->agent->company,
                user: $this->user,
                agent: $this->agent,
                eventType: $eventType,
            ))->execute();
        }

        return $eventTypes;
    }

    /**
     * @return list<string>
     */
    public static function eventTypes(): array
    {
        return [
            LeadMessageLedgerService::RECEIVED,
            LeadMessageLedgerService::SENT,
            Handoff::LEDGER_PREFIX . HandoffStageKindEnum::ACKNOWLEDGED->value,
            Handoff::LEDGER_PREFIX . HandoffStageKindEnum::ACTION_TAKEN->value,
            Handoff::LEDGER_PREFIX . HandoffStageKindEnum::RESOLVED->value,
        ];
    }
}
