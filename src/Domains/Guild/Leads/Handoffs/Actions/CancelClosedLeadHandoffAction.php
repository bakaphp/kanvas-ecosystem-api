<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Actions;

use Kanvas\Guild\Leads\Handoffs\Enums\HandoffStageKindEnum;
use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * A closed lead needs nobody, so its open handoff ends with it. Cancelled and not resolved: closing
 * the lead does not show that anyone met what the customer needed.
 */
class CancelClosedLeadHandoffAction
{
    public const string REASON = 'The lead was closed.';

    public function __construct(
        protected readonly Lead $lead,
    ) {
    }

    public function execute(): ?Handoff
    {
        $handoff = Handoff::openFor($this->lead);

        if ($handoff === null) {
            return null;
        }

        return $handoff->getConnection()->transaction(
            // Someone may have closed it between the read and the lock.
            fn (): ?Handoff => $handoff->refreshForUpdate()->isOpen()
                ? new MoveHandoffAction(
                    handoff: $handoff,
                    to: HandoffStageKindEnum::CANCELLED,
                    reason: self::REASON,
                )->execute()
                : null
        );
    }
}
