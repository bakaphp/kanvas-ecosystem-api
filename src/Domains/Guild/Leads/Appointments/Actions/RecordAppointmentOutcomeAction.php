<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Appointments\Actions;

use Illuminate\Database\Eloquent\Builder;
use Kanvas\Event\Events\Enums\EventStatusEnum;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Events\Models\EventStatus;
use Kanvas\Guild\Leads\Appointments\Enums\OutcomeSourceEnum;
use Kanvas\Guild\Leads\Appointments\Support\AppointmentReconciliation;

/**
 * Shown is the Event's Completed status, missed its Missed one. Written without model events: an Event
 * `updated` rule must not push the appointment back to the CRM it was read from.
 */
class RecordAppointmentOutcomeAction
{
    public function __construct(
        protected Event $event,
        protected EventStatusEnum $status,
        protected OutcomeSourceEnum $source,
    ) {
    }

    /**
     * @return bool false when the Event was already decided, and kept that outcome
     */
    public function execute(): bool
    {
        $status = EventStatus::firstOrCreate(
            [
                'companies_id' => $this->event->companies_id,
                'apps_id' => $this->event->apps_id,
                'name' => $this->status->value,
            ],
            ['users_id' => $this->event->users_id]
        );

        // One conditional update: the CRM pull and the reconciliation both decide Events, and whichever
        // read the Event first must not write over what the other decided since.
        $finished = array_column(EventStatusEnum::finished(), 'value');
        $written = Event::query()
            ->whereKey($this->event->getKey())
            ->whereDoesntHave('eventStatus', fn (Builder $current) => $current->whereIn('name', $finished))
            ->update(['event_status_id' => $status->getId()]);

        $this->event->refresh();

        if ($written === 0) {
            return false;
        }

        AppointmentReconciliation::of($this->event)->recordOutcome($this->source);

        return true;
    }
}
