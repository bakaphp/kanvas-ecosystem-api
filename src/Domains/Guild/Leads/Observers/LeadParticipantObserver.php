<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Observers;

use Kanvas\Guild\Leads\Actions\Timeline\AttachLeadEventsToPersonAction;
use Kanvas\Guild\Leads\Models\LeadParticipant;
use Throwable;

final class LeadParticipantObserver
{
    /**
     * On the model and not in AddLeadParticipantAction: the CRM pulls add co-buyers through
     * Lead::addCoBuyerParticipant(), which never runs that action. Best effort, the participant is
     * already saved.
     */
    public function created(LeadParticipant $participant): void
    {
        if ($participant->lead === null || $participant->people === null) {
            return;
        }

        try {
            new AttachLeadEventsToPersonAction($participant->lead, $participant->people)->execute();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
