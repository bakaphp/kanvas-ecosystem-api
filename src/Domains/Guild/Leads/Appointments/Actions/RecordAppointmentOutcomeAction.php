<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Appointments\Actions;

use Illuminate\Database\Eloquent\Builder;
use Kanvas\Event\Events\Enums\EventStatusEnum;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Events\Models\EventStatus;
use Kanvas\Event\Events\Models\EventVersion;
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
        // The version a visit log was read for: the outcome of that day is not the outcome of another.
        protected ?EventVersion $decidedOn = null,
    ) {
    }

    /**
     * @return bool false when the Event was already decided or moved since it was read, and stays as it is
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
        // read the Event first must not write over what the other decided, or moved, since.
        $finished = array_column(EventStatusEnum::finished(), 'value');
        $written = Event::query()
            ->whereKey($this->event->getKey())
            ->whereDoesntHave('eventStatus', fn (Builder $current) => $current->whereIn('name', $finished))
            ->when($this->decidedOn !== null, fn (Builder $event) => $this->stillOn($event, $this->decidedOn))
            ->update(['event_status_id' => $status->getId()]);

        $this->event->refresh();

        if ($written === 0) {
            return false;
        }

        AppointmentReconciliation::of($this->event)->recordOutcome(
            $this->source,
            $this->decidedOn?->start_at ?? $this->event->startsAt()
        );

        return true;
    }

    /**
     * Still the latest version, and still starting when it was read. A reschedule either edits the
     * version or adds one, and the versions it replaced stay on the Event.
     */
    private function stillOn(Builder $event, EventVersion $version): Builder
    {
        return $event
            ->whereHas(
                'versions',
                fn (Builder $current) => $current->whereKey($version->getKey())->where('start_at', $version->start_at)
            )
            ->whereDoesntHave('versions', fn (Builder $newer) => $newer->where('id', '>', $version->getKey()));
    }
}
