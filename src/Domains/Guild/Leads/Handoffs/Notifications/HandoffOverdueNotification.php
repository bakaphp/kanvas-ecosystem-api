<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Notifications;

use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Kanvas\Intelligence\Enums\HandOffTemplateEnum;
use Kanvas\Intelligence\Notifications\HandOffNotification;
use Kanvas\Users\Models\Users;

/**
 * Tells a manager that a handoff is still open past the time a person had to resolve it.
 */
class HandoffOverdueNotification extends HandOffNotification
{
    public function __construct(Handoff $handoff, Users $manager)
    {
        $lead = $handoff->lead;
        $owner = $handoff->owner ?? $lead->owner ?? $lead->user;

        parent::__construct($lead, HandOffTemplateEnum::OVERDUE_EMAIL->value, [
            'lead' => $lead,
            'company' => $lead->company,
            'app' => $lead->app,
            'user' => $manager,
            'handoff_id' => $handoff->getKey(),
            'handoff_type' => $handoff->handoff_type,
            'lead_name' => $lead->people->name,
            'lead_id' => $lead->getId(),
            'people_id' => $lead->people->getId(),
            'branch_id' => $lead->companies_branches_id,
            'owner_name' => $owner->displayname,
            'need' => $handoff->need,
            'urgency' => $handoff->urgency->value,
            'due_at' => $handoff->due_at?->toDayDateTimeString(),
            'overdue_minutes' => (int) $handoff->due_at?->diffInMinutes(now()),
            'conversation_summary' => $handoff->summary,
        ]);

        $this->setSubject('Lead Handoff Overdue - ' . $lead->people->name);
        $this->setPushTemplateName(HandOffTemplateEnum::OVERDUE_PUSH->value);
        $this->setSmsTemplateName(HandOffTemplateEnum::OVERDUE_SMS->value);
        $this->setDatabaseTemplateName(HandOffTemplateEnum::OVERDUE_DATABASE->value);
        $this->narrowToCompanyChannels($lead->company);
    }
}
