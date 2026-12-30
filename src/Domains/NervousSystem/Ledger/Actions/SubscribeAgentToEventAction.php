<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Ledger\Actions;

use Kanvas\NervousSystem\Ledger\DataTransferObject\EventSubscription as EventSubscriptionData;
use Kanvas\NervousSystem\Ledger\Models\EventSubscription;

/**
 * One row per agent and event type: subscribing again updates it, and brings back one that was
 * removed.
 */
class SubscribeAgentToEventAction
{
    public function __construct(
        protected readonly EventSubscriptionData $data,
    ) {
    }

    public function execute(): EventSubscription
    {
        $subscription = EventSubscription::withTrashed()->firstOrNew([
            'apps_id' => $this->data->agent->apps_id,
            'companies_id' => $this->data->agent->companies_id,
            'agent_id' => $this->data->agent->getId(),
            'event_type' => $this->data->eventType,
        ]);

        if (! $subscription->exists) {
            $subscription->users_id = $this->data->user->getId();
        }

        $subscription->instruction = $this->data->instruction;
        $subscription->is_active = $this->data->isActive;
        $subscription->is_deleted = false;
        $subscription->saveOrFail();

        return $subscription;
    }
}
