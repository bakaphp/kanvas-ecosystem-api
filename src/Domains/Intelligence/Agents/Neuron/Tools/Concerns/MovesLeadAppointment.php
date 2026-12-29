<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

use Baka\Support\Str;
use Carbon\Carbon;
use Kanvas\Event\Events\Actions\UpdateEventAction;
use Kanvas\Event\Events\Enums\EventStatusEnum;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Enums\ToolOutcomeEnum;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsOwnerCalendarForTool;
use Throwable;

/**
 * Moving a lead's appointment in place: one event, one time, the previous slot freed. Shared by the
 * reschedule tool and by a booking made for a lead that already has an appointment, so "change the
 * time" lands on the same calendar state whichever tool the agent reached for.
 */
trait MovesLeadAppointment
{
    use GuardsOwnerCalendarForTool;

    /**
     * The booked time in words, in the time's own timezone (the company's): "Tuesday, December 15 at
     * 2:30 PM". The agent confirms with this instead of working out the weekday, which it got wrong.
     * English: the tool doesn't know the agent's language, and the agent says it in its own.
     */
    protected static function spokenTime(Carbon $start): string
    {
        return $start->format('l, F j \\a\\t g:i A');
    }

    /**
     * @return array<string, mixed>
     */
    protected function moveAppointment(
        Lead $lead,
        Event $event,
        Carbon $start,
        Carbon $end,
        ?string $title = null,
        ?string $description = null,
    ): array {
        $tz = $start->getTimezone()->getName();

        if ($event->eventStatus?->name === EventStatusEnum::CANCELLED->value) {
            return $this->withOutcome(ToolOutcomeEnum::DENIED, [
                'status' => 'error',
                'message' => "Appointment {$event->uuid} is cancelled, so it was not moved. "
                    . 'Book a new one with create_calendar_event instead.',
            ]);
        }

        // get_lead_ref treats the latest version as the live appointment; move that one.
        $version = $event->versions()->where('is_deleted', 0)->orderByDesc('id')->first();
        if ($version === null) {
            return [
                'status' => 'error',
                'message' => "Appointment {$event->uuid} has no schedulable version to move.",
            ];
        }

        // The visit is with whoever owns the lead now, so a move is checked against that calendar and
        // lands on it. A lead reassigned without model events still has its appointment on the previous
        // owner's calendar until this runs.
        $owner = $lead->owner ?? $version->user;

        return $this->writeIfOwnerIsFree(
            lead: $lead,
            owner: $owner,
            start: $start,
            end: $end,
            write: function () use (
                $lead,
                $event,
                $version,
                $owner,
                $start,
                $end,
                $tz,
                $title,
                $description
            ): array {
                $title = Str::trimToNull($title);
                $description = Str::trimToNull($description);

                try {
                    $version->assignTo($owner);

                    // Clear stale dates left on older versions (e.g. by an earlier create-as-reschedule)
                    // so availability frees the previous slot and the event holds exactly one date.
                    $event->versions()
                        ->where('id', '!=', $version->getId())
                        ->get()
                        ->each(fn ($staleVersion) => $staleVersion->dates()->delete());

                    // Renamed here rather than through UpdateEventAction: that action regenerates the
                    // event slug from the name alone, which collides with any other event that has
                    // the same title.
                    if ($title !== null) {
                        $event->update(['name' => $title]);
                        $version->update(['name' => $title]);
                    }

                    $updateData = [
                        'start_at' => $start->copy()->utc(),
                        'end_at' => $end->copy()->utc(),
                        'dates' => [
                            [
                                'date' => $start->format('Y-m-d'),
                                'start_time' => $start->format('H:i'),
                                'end_time' => $end->format('H:i'),
                            ],
                        ],
                    ];
                    if ($description !== null) {
                        $updateData['description'] = $description;
                    }

                    new UpdateEventAction($version, $updateData)->execute();
                } catch (ValidationException $e) {
                    return $this->withOutcome(ToolOutcomeEnum::INVALID_ARGS, [
                        'status' => 'error',
                        'message' => 'The appointment was not moved: ' . $e->getMessage(),
                    ]);
                } catch (Throwable $e) {
                    report($e);

                    return $this->withOutcome(ToolOutcomeEnum::PROVIDER_ERROR, [
                        'status' => 'error',
                        'message' => 'Failed to reschedule the appointment: ' . $e->getMessage(),
                    ]);
                }

                return $this->appointmentSaved([
                    'status' => 'success',
                    'lead_id' => $lead->getId(),
                    'booked_time_spoken' => self::spokenTime($start),
                    'event' => [
                        'id' => $event->getId(),
                        'uuid' => $event->uuid,
                        'name' => $title ?? $event->name,
                        'start_local' => $start->toIso8601String(),
                        'end_local' => $end->toIso8601String(),
                        'company_timezone' => $tz,
                        'moved' => true,
                    ],
                ], $version);
            },
            excludeEventId: $event->getId(),
        );
    }
}
