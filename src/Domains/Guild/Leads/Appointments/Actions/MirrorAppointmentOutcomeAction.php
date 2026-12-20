<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Appointments\Actions;

use Kanvas\Event\Events\Enums\EventStatusEnum;
use Kanvas\Event\Events\Models\EventStatus;
use Kanvas\Guild\Leads\Appointments\Enums\LeadAppointmentStatusEnum;
use Kanvas\Guild\Leads\Appointments\Models\LeadAppointment;

/**
 * The row decides; the Event carries the outcome so the lead page and the agent see it. Saved quietly:
 * an Event `updated` rule must not push the appointment back to the CRM it was read from.
 */
class MirrorAppointmentOutcomeAction
{
    public function __construct(
        protected LeadAppointment $appointment,
    ) {
    }

    public function execute(): void
    {
        $event = $this->appointment->event;

        $name = match ($this->appointment->status) {
            LeadAppointmentStatusEnum::SHOWN => EventStatusEnum::COMPLETED->value,
            LeadAppointmentStatusEnum::MISSED => EventStatusEnum::MISSED->value,
            default => null,
        };

        if ($event === null || $name === null) {
            return;
        }

        $status = EventStatus::firstOrCreate(
            [
                'companies_id' => $event->companies_id,
                'apps_id' => $event->apps_id,
                'name' => $name,
            ],
            ['users_id' => $event->users_id]
        );

        $event->event_status_id = $status->getId();
        $event->saveQuietly();
    }
}
