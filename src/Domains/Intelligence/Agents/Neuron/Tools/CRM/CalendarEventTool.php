<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Carbon\Carbon;
use Kanvas\Event\Events\Actions\CreateEventAction;
use Kanvas\Event\Events\DataTransferObject\Event as EventData;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Events\Models\EventCategory;
use Kanvas\Event\Events\Models\EventClass;
use Kanvas\Event\Events\Models\EventStatus;
use Kanvas\Event\Events\Models\EventType;
use Kanvas\Event\Events\Services\ResourceAppointmentService;
use Kanvas\Event\Themes\Models\Theme;
use Kanvas\Event\Themes\Models\ThemeArea;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Enums\ToolOutcomeEnum;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\MovesLeadAppointment;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesLeadForTool;
use NeuronAI\Tools\ArrayProperty;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;
use Throwable;

#[AgentTool(name: 'Calendar Event', category: 'crm')]
class CalendarEventTool extends Tool
{
    use MovesLeadAppointment;
    use ResolvesLeadForTool;

    protected string $name = 'create_calendar_event';

    protected ?string $description = 'Create a NEW internal calendar event (appointment / demo) for the lead owner in the Kanvas Event domain. '
        . 'Call get_event_configuration first and pass all six company-scoped configuration IDs returned by it. '
        . 'Use this once the prospect has agreed on a specific date and time. '
        . 'A time that overlaps the owner\'s calendar is refused, so check get_user_availability first. '
        . 'When the result has lead_notified: true the lead was already emailed a confirmation — do not send your own. '
        . 'A lead holds ONE upcoming appointment: when it already has one, this moves that appointment to the new '
        . 'time instead of booking a second (the result says rescheduled: true, and the event is the same one). '
        . 'Pass separate_appointment=true only when the lead needs another appointment in addition to the one '
        . 'already booked. '
        . 'Use cancel_calendar_event to cancel. '
        . 'Confirm the booking with the result\'s booked_time_spoken (the day and time in words), never a '
        . 'weekday you worked out yourself.';

    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'lead_id',
                type: PropertyType::INTEGER,
                description: 'The ID of the lead the event is for. Resolves company, owner, and timezone.',
                required: true,
            ),
            new ToolProperty(
                name: 'title',
                type: PropertyType::STRING,
                description: 'The event title (e.g., "Product demo with John Doe").',
                required: true,
            ),
            new ArrayProperty(
                name: 'attendee_emails',
                description: 'Additional attendee emails for the event. The lead email is added automatically.',
                required: true,
                items: new ToolProperty(
                    name: 'email',
                    type: PropertyType::STRING,
                    description: 'A single attendee email address.',
                    required: true,
                ),
            ),
            new ToolProperty(
                name: 'start_datetime',
                type: PropertyType::STRING,
                description: 'Start datetime in the company timezone, format YYYY-MM-DD HH:MM (24h).',
                required: true,
            ),
            new ToolProperty(
                name: 'end_datetime',
                type: PropertyType::STRING,
                description: 'End datetime in the company timezone, format YYYY-MM-DD HH:MM (24h).',
                required: true,
            ),
            new ToolProperty(
                name: 'description',
                type: PropertyType::STRING,
                description: 'Optional event description / agenda.',
                required: false,
            ),
            new ToolProperty(
                name: 'meeting_link',
                type: PropertyType::STRING,
                description: 'Optional meeting URL (Zoom / Meet / etc.) to attach to the event.',
                required: false,
            ),
            new ToolProperty(
                name: 'theme_id',
                type: PropertyType::INTEGER,
                description: 'Theme ID returned by get_event_configuration.',
                required: true,
            ),
            new ToolProperty(
                name: 'theme_area_id',
                type: PropertyType::INTEGER,
                description: 'Theme area ID returned by get_event_configuration.',
                required: true,
            ),
            new ToolProperty(
                name: 'status_id',
                type: PropertyType::INTEGER,
                description: 'Event status ID returned by get_event_configuration.',
                required: true,
            ),
            new ToolProperty(
                name: 'type_id',
                type: PropertyType::INTEGER,
                description: 'Event type ID returned by get_event_configuration.',
                required: true,
            ),
            new ToolProperty(
                name: 'class_id',
                type: PropertyType::INTEGER,
                description: 'Event class ID returned by get_event_configuration.',
                required: true,
            ),
            new ToolProperty(
                name: 'category_id',
                type: PropertyType::INTEGER,
                description: 'Event category ID returned by get_event_configuration.',
                required: true,
            ),
            new ToolProperty(
                name: 'separate_appointment',
                type: PropertyType::BOOLEAN,
                description: 'true only to book another appointment in addition to one the lead already has. '
                    . 'Omit to change the time of the existing one.',
                required: false,
            ),
        ];
    }

    public function __invoke(
        int $lead_id,
        string $title,
        array $attendee_emails,
        string $start_datetime,
        string $end_datetime,
        ?string $description = null,
        ?string $meeting_link = null,
        ?int $theme_id = null,
        ?int $theme_area_id = null,
        ?int $status_id = null,
        ?int $type_id = null,
        ?int $class_id = null,
        ?int $category_id = null,
        ?bool $separate_appointment = null,
    ): array {
        $result = $this->resolveLeadOrError($lead_id);
        if (is_array($result)) {
            return $result;
        }
        $lead = $result;

        $company = $lead->company;
        $owner = $lead->owner;

        $attendee_emails = $this->resolveAttendeeEmails($lead, $attendee_emails);

        if ($owner === null) {
            return [
                'status' => 'error',
                'message' => 'Lead has no owner. Cannot create an event without a salesperson assigned.',
            ];
        }

        $tz = $company->timezone ?? 'UTC';

        try {
            // A value that carries its own offset keeps it when parsed, and the calendar stores the company's clock.
            $start = Carbon::parse($start_datetime, $tz)->setTimezone($tz);
            $end = Carbon::parse($end_datetime, $tz)->setTimezone($tz);
        } catch (Throwable $e) {
            return [
                'status' => 'error',
                'message' => 'Invalid start_datetime or end_datetime. Use YYYY-MM-DD HH:MM. ' . $e->getMessage(),
            ];
        }

        if ($end->lte($start)) {
            return [
                'status' => 'error',
                'message' => 'end_datetime must be after start_datetime.',
            ];
        }

        if (! $start->isSameDay($end)) {
            return [
                'status' => 'error',
                'message' => 'Appointments must start and end on the same local calendar date.',
            ];
        }

        if (! ($separate_appointment ?? false)) {
            $booked = $this->moveOrKeepTheAppointmentAlreadyBooked(
                $lead,
                $start,
                $end,
                $title,
                $description
            );

            if ($booked !== null) {
                return $booked;
            }
        }

        $configurationIds = [
            'theme_id' => $theme_id,
            'theme_area_id' => $theme_area_id,
            'status_id' => $status_id,
            'type_id' => $type_id,
            'class_id' => $class_id,
            'category_id' => $category_id,
        ];
        $providedConfigurationIds = array_filter($configurationIds, static fn (?int $id): bool => $id !== null);

        // Keep the legacy all-default path temporarily, but never allow a partially specified configuration.
        if ($providedConfigurationIds !== [] && count($providedConfigurationIds) !== count($configurationIds)) {
            return [
                'status' => 'error',
                'message' => 'Incomplete Event configuration. Call get_event_configuration and pass theme_id, '
                    . 'theme_area_id, status_id, type_id, class_id, and category_id.',
            ];
        }

        if ($providedConfigurationIds !== []) {
            $models = [
                'theme_id' => Theme::class,
                'theme_area_id' => ThemeArea::class,
                'status_id' => EventStatus::class,
                'type_id' => EventType::class,
                'class_id' => EventClass::class,
                'category_id' => EventCategory::class,
            ];

            foreach ($models as $field => $modelClass) {
                $exists = $modelClass::query()
                    ->where('id', $configurationIds[$field])
                    ->where('apps_id', $lead->apps_id)
                    ->where('companies_id', $company->getId())
                    ->where('is_deleted', 0)
                    ->exists();

                if (! $exists) {
                    return [
                        'status' => 'error',
                        'message' => "Invalid {$field}. Use an ID returned by get_event_configuration for this lead.",
                    ];
                }
            }

            $category = EventCategory::getById((int) $category_id);
            if ((int) $category->event_type_id !== $type_id || (int) $category->event_class_id !== $class_id) {
                return [
                    'status' => 'error',
                    'message' => 'The selected category does not belong to the selected event type and class. '
                        . 'Use the event_type_id and event_class_id returned with the category.',
                ];
            }
        }

        $attendeeBlock = $attendee_emails === [] ? '' : "\nAttendees: " . implode(', ', $attendee_emails);
        $fullDescription = trim(($description ?? '') . $attendeeBlock);

        $eventInput = [
            'name' => $title,
            'description' => $fullDescription !== '' ? $fullDescription : null,
            'meeting_link' => $meeting_link,
            'theme_id' => $theme_id,
            'theme_area_id' => $theme_area_id,
            'status_id' => $status_id,
            'type_id' => $type_id,
            'class_id' => $class_id,
            'category_id' => $category_id,
            'resource' => $lead,
            'participants' => $this->leadParticipants($lead),
            'start_at' => $start,
            'end_at' => $end,
            'dates' => [
                [
                    'date' => $start->format('Y-m-d'),
                    'start_time' => $start->format('H:i'),
                    'end_time' => $end->format('H:i'),
                ],
            ],
            'resources' => [
                [
                    'resources_id' => $lead->getId(),
                    'resources_type' => 'lead',
                ],
            ],
        ];

        return $this->writeIfOwnerIsFree(
            lead: $lead,
            owner: $owner,
            start: $start,
            end: $end,
            write: function () use ($lead, $owner, $company, $eventInput, $attendee_emails, $start, $end, $tz): array {
                try {
                    $event = new CreateEventAction(
                        EventData::from(
                            $lead->app,
                            $owner,
                            $company,
                            $eventInput
                        ),
                        [
                            // An event is keyed on its title within the company. Without this, a second
                            // booking under the same title updates the first event, another lead's included.
                            'slug_suffix' => 'lead-' . $lead->getId() . '-' . $start->format('YmdHi'),
                            'google_calendar' => [
                                'attendee_emails' => array_values(array_unique($attendee_emails)),
                            ],
                        ]
                    )->execute();
                } catch (ValidationException $e) {
                    return $this->withOutcome(ToolOutcomeEnum::INVALID_ARGS, [
                        'status' => 'error',
                        'message' => 'Nothing was booked: ' . $e->getMessage(),
                    ]);
                } catch (Throwable $e) {
                    report($e);

                    return $this->withOutcome(ToolOutcomeEnum::PROVIDER_ERROR, [
                        'status' => 'error',
                        'message' => 'Failed to create event: ' . $e->getMessage(),
                        'hint' => 'The Event domain may need default Theme/ThemeArea/EventStatus/EventType/EventCategory/EventClass rows configured for this company.',
                    ]);
                }

                $event->markBookedByAi();

                return $this->appointmentSaved([
                    'status' => 'success',
                    'lead_id' => $lead->getId(),
                    'booked_time_spoken' => self::spokenTime($start),
                    'event' => [
                        'id' => $event->getId(),
                        'uuid' => $event->uuid,
                        'name' => $event->name,
                        'start_local' => $start->toIso8601String(),
                        'end_local' => $end->toIso8601String(),
                        'company_timezone' => $tz,
                        'owner_user_id' => $owner->getId(),
                        'attendees' => $attendee_emails,
                        'meeting_link' => $event->meeting_link,
                    ],
                ], $event->versions()->first());
            },
        );
    }

    /**
     * Only the lead: making the extra attendees participants would create a CRM People record for
     * every colleague the agent copies in.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function leadParticipants(Lead $lead): array
    {
        $email = $this->resolveAttendeeEmails($lead, [])[0] ?? null;

        if ($email === null || $lead->company->defaultBranch === null) {
            return [];
        }

        return [
            [
                'firstname' => $lead->people?->firstname ?? $lead->firstname,
                'lastname' => $lead->people?->lastname ?? $lead->lastname,
                'contacts' => [
                    [
                        'contacts_types_id' => ContactTypeEnum::EMAIL->value,
                        'value' => $email,
                    ],
                ],
            ],
        ];
    }

    /**
     * Always invite the lead without relying on the agent to repeat contact data.
     *
     * @param array<int, mixed> $additionalEmails
     * @return array<int, string>
     */
    protected function resolveAttendeeEmails(Lead $lead, array $additionalEmails): array
    {
        return collect([$lead->email, ...$additionalEmails])
            ->filter(fn (mixed $email): bool => is_string($email) && filter_var(trim($email), FILTER_VALIDATE_EMAIL) !== false)
            ->map(fn (string $email): string => strtolower(trim($email)))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * What a booking means for a lead that already has an appointment to come: the same time is the
     * same appointment, another time is that appointment moved. Null when there is nothing booked and
     * the caller books a new one.
     *
     * @return array<string, mixed>|null
     */
    private function moveOrKeepTheAppointmentAlreadyBooked(
        Lead $lead,
        Carbon $start,
        Carbon $end,
        string $title,
        ?string $description
    ): ?array {
        $tz = $start->getTimezone()->getName();
        $upcoming = ResourceAppointmentService::upcoming($lead, $tz);

        if ($upcoming->isEmpty()) {
            return null;
        }

        $describe = static fn (Event $event): array => [
            'uuid' => $event->uuid,
            'name' => $event->name,
            'start_local' => ResourceAppointmentService::startsAt($event, $tz)?->toIso8601String(),
            'end_local' => ResourceAppointmentService::endsAt($event, $tz)?->toIso8601String(),
        ];

        if ($upcoming->count() > 1) {
            return $this->invalidArgs(
                'This lead has more than one upcoming appointment, so nothing was booked or moved.',
                ['status' => 'error', 'upcoming' => $upcoming->map($describe)->all()],
                'To change one, call reschedule_calendar_event with its uuid. '
                    . 'To add another, call again with separate_appointment=true.',
            );
        }

        $existing = $upcoming->first();

        if (ResourceAppointmentService::startsAt($existing, $tz)?->equalTo($start)
            && ResourceAppointmentService::endsAt($existing, $tz)?->equalTo($end)) {
            return $this->noop(
                [
                    'status' => 'success',
                    'lead_id' => $lead->getId(),
                    'booked_time_spoken' => self::spokenTime($start),
                    'event' => ['id' => $existing->getId(), ...$describe($existing)],
                    'message' => 'This lead is already booked for exactly this time. Nothing was added.',
                ],
                'Confirm that existing appointment to the prospect.',
            );
        }

        $moved = $this->moveAppointment(
            lead: $lead,
            event: $existing,
            start: $start,
            end: $end,
            title: $title,
            description: $description,
        );

        if (($moved['status'] ?? null) !== 'success') {
            return $moved;
        }

        return [
            ...$moved,
            'rescheduled' => true,
            'previous' => $describe($existing),
            'message' => 'The lead already had an appointment, so it was moved to this time. '
                . 'There is one appointment, not two.',
        ];
    }
}
