<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Elead\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Foundation\Events\Dispatchable;
use Override;

/**
 * Tells the SalesAssist extension that a sync banner's custom fields are on the lead. Dispatch it
 * only after writing them: the client re-reads the lead once per event. The channel is public, so it
 * carries the action and nothing about the customer. A failed push is reported and never stops the
 * eLead step that wrote the fields, which still has people data to save.
 */
class LeadBannerReadyEvent implements ShouldBroadcast, ShouldRescue
{
    use Dispatchable;
    use InteractsWithSockets;

    public const string CO_BUYER_ADDED = 'cobuyer-imported';

    public string $broadcastQueue = 'broadcasts';

    public function __construct(
        public readonly string $leadUuid,
        public readonly string $action
    ) {
    }

    #[Override]
    public function broadcastOn(): Channel
    {
        return new Channel('lead-banner-' . $this->leadUuid);
    }

    public function broadcastAs(): string
    {
        return 'lead.banner.ready';
    }

    public function broadcastWith(): array
    {
        return ['action' => $this->action];
    }
}
