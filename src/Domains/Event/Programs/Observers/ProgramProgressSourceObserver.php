<?php

declare(strict_types=1);

namespace Kanvas\Event\Programs\Observers;

use Illuminate\Database\Eloquent\Model;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Events\Models\EventStatus;
use Kanvas\Event\Events\Models\EventVersion;
use Kanvas\Event\Events\Models\EventVersionParticipant;
use Kanvas\Event\Participants\Models\Participant;
use Kanvas\Event\Participants\Models\ParticipantType;
use Kanvas\Event\Programs\Services\ProgramProgressService;

/**
 * Attached to every model a person's program progress is read from. Each one only says which
 * programs went stale; the rebuild itself is always the whole program, on the queue.
 */
class ProgramProgressSourceObserver
{
    private const array WATCHED = [
        EventVersionParticipant::class => [
            'is_deleted',
            'participant_type_id',
            'participant_id',
            'event_version_id',
        ],
        EventVersion::class => [
            'is_deleted',
            'start_at',
            'end_at',
            'event_status_id',
        ],
        Event::class => [
            'is_deleted',
            'event_status_id',
        ],
        ParticipantType::class => ['counts_as_attendance'],
        // What EventStatus::cancelledKeySql() reads: a rename can make a status the cancelled one.
        EventStatus::class => [
            'name',
            'slug',
        ],
        Participant::class => [
            'is_deleted',
            'people_id',
        ],
    ];

    public function saved(Model $model): void
    {
        // A new version, event or participant has no registrations yet, and a new type is on none.
        $isNewRegistration = $model instanceof EventVersionParticipant && $model->wasRecentlyCreated;

        if ($isNewRegistration || $model->wasChanged(self::WATCHED[$model::class] ?? [])) {
            $this->queue($model);
        }
    }

    public function deleted(Model $model): void
    {
        // The rule joins a type or a status by id whether or not it is deleted.
        if (! $model instanceof ParticipantType && ! $model instanceof EventStatus) {
            $this->queue($model);
        }
    }

    protected function queue(Model $model): void
    {
        $service = new ProgramProgressService();

        match (true) {
            // By id, and both sides of a move: `saved` runs before the original is synced, and a
            // loaded `eventVersion` relation still holds the version the registration left.
            $model instanceof EventVersionParticipant => $service->queueForVersions([
                (int) $model->event_version_id,
                (int) $model->getOriginal('event_version_id'),
            ]),
            $model instanceof EventVersion => $service->queueForEvent((int) $model->event_id),
            $model instanceof Event => $service->queueForEvent($model->getId()),
            $model instanceof ParticipantType, $model instanceof EventStatus => $service->queueForCompany(
                (int) $model->apps_id,
                (int) $model->companies_id
            ),
            $model instanceof Participant => $service->queueForParticipant($model->getId()),
            default => null,
        };
    }
}
