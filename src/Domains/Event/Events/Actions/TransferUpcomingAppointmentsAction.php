<?php

declare(strict_types=1);

namespace Kanvas\Event\Events\Actions;

use Baka\Users\Contracts\UserInterface;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Events\Services\ResourceAppointmentService;

/**
 * A record that changes hands takes its appointments with it. Left on the previous owner's calendar,
 * the new owner reads as free at that time and gets booked over it.
 */
class TransferUpcomingAppointmentsAction
{
    public function __construct(
        private readonly Model $resource,
        private readonly UserInterface $owner,
        private readonly string $timezone,
    ) {
    }

    public function execute(): int
    {
        $appointments = ResourceAppointmentService::upcoming($this->resource, $this->timezone);

        $appointments->each(fn (Event $event) => $event->versions->first()?->assignTo($this->owner));

        return $appointments->count();
    }
}
