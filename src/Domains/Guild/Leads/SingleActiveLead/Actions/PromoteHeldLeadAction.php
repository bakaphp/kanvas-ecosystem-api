<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\SingleActiveLead\Actions;

use Kanvas\Guild\Customers\Actions\RecordPeopleNoteAction;
use Kanvas\Guild\Leads\Actions\Timeline\WriteLeadEventMessageAction;
use Kanvas\Guild\Leads\Enums\LeadTimelineEventEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Throwable;

final class PromoteHeldLeadAction
{
    public function __construct(
        private readonly Lead $lead,
        private readonly ?Lead $closedLead,
    ) {
    }

    public function execute(): Lead
    {
        $this->lead->leads_status_id = LeadStatus::getDefault($this->lead->app, $this->lead->company)->getId();
        $this->lead->saveOrFail();

        try {
            new WriteLeadEventMessageAction($this->lead, LeadTimelineEventEnum::PROMOTED)->execute();

            if ($this->lead->people !== null) {
                new RecordPeopleNoteAction($this->lead->people)->recordAiControl(sprintf(
                    '%s became the active lead%s.',
                    $this->lead->title,
                    $this->closedLead !== null ? ' after ' . $this->closedLead->title . ' closed' : '',
                ));
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $this->lead;
    }
}
