<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Appointments\Actions;

use Kanvas\Event\Events\Enums\EventStatusEnum;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Events\Models\EventStatus;
use Kanvas\Guild\Leads\Appointments\Enums\OutcomeSourceEnum;
use Kanvas\Guild\Leads\Appointments\Support\AppointmentReconciliation;

/**
 * Shown is the Event's Completed status, missed its Missed one. Saved quietly: an Event `updated` rule
 * must not push the appointment back to the CRM it was read from.
 */
class RecordAppointmentOutcomeAction
{
    public function __construct(
        protected Event $event,
        protected EventStatusEnum $status,
        protected OutcomeSourceEnum $source,
    ) {
    }

    public function execute(): void
    {
        $status = EventStatus::firstOrCreate(
            [
                'companies_id' => $this->event->companies_id,
                'apps_id' => $this->event->apps_id,
                'name' => $this->status->value,
            ],
            ['users_id' => $this->event->users_id]
        );

        $this->event->event_status_id = $status->getId();
        $this->event->saveQuietly();
        $this->event->unsetRelation('eventStatus');

        AppointmentReconciliation::of($this->event)->recordOutcome($this->source);
    }
}
