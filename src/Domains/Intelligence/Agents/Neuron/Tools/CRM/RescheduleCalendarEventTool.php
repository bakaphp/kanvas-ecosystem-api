<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Carbon\Carbon;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\MovesLeadAppointment;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesLeadForTool;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;
use Throwable;

#[AgentTool(name: 'Reschedule Calendar Event', category: 'crm')]
class RescheduleCalendarEventTool extends Tool
{
    use MovesLeadAppointment;
    use ResolvesLeadForTool;

    protected string $name = 'reschedule_calendar_event';

    protected ?string $description = 'Move an EXISTING appointment to a new date/time. Use this — NOT create_calendar_event — '
        . 'whenever the prospect wants to change a meeting that is already on the calendar. '
        . 'Pass the event_uuid from get_lead_ref appointments.upcoming[].uuid. The previous slot is '
        . 'freed automatically (the appointment is moved in place, not duplicated). '
        . 'Check get_user_availability first so the new time is real. '
        . 'When the result has lead_notified: true the lead was already emailed the new time — do not send your own. '
        . 'Confirm the new time with the result\'s booked_time_spoken, never a weekday you worked out yourself.';

    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'lead_id',
                type: PropertyType::INTEGER,
                description: 'The ID of the lead the appointment belongs to.',
                required: true,
            ),
            new ToolProperty(
                name: 'event_uuid',
                type: PropertyType::STRING,
                description: 'The uuid of the appointment to move, taken from get_lead_ref appointments.upcoming[].uuid.',
                required: true,
            ),
            new ToolProperty(
                name: 'start_datetime',
                type: PropertyType::STRING,
                description: 'New start datetime in the company timezone, format YYYY-MM-DD HH:MM (24h).',
                required: true,
            ),
            new ToolProperty(
                name: 'end_datetime',
                type: PropertyType::STRING,
                description: 'New end datetime in the company timezone, format YYYY-MM-DD HH:MM (24h).',
                required: true,
            ),
            new ToolProperty(
                name: 'title',
                type: PropertyType::STRING,
                description: 'Optional new title. Omit to keep the current one.',
                required: false,
            ),
            new ToolProperty(
                name: 'description',
                type: PropertyType::STRING,
                description: 'Optional new description / agenda. Omit to keep the current one.',
                required: false,
            ),
        ];
    }

    public function __invoke(
        int $lead_id,
        string $event_uuid,
        string $start_datetime,
        string $end_datetime,
        ?string $title = null,
        ?string $description = null,
    ): array {
        $result = $this->resolveLeadOrError($lead_id);
        if (is_array($result)) {
            return $result;
        }
        $lead = $result;

        $company = $lead->company;
        $tz = $company->timezone ?? 'UTC';

        try {
            $event = Event::getByUuidFromCompanyApp($event_uuid, $company, $lead->app);
        } catch (ModelNotFoundException) {
            return [
                'status' => 'error',
                'message' => "No appointment found with uuid {$event_uuid}. Call get_lead_ref and use an "
                    . 'event_uuid from appointments.upcoming — do not invent one.',
            ];
        }

        if ((int) $event->resources_id !== $lead->getId() || $event->resources_type !== Lead::class) {
            return [
                'status' => 'error',
                'message' => "Appointment {$event_uuid} does not belong to lead {$lead_id}. Refusing to move it.",
            ];
        }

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

        return $this->moveAppointment(
            lead: $lead,
            event: $event,
            start: $start,
            end: $end,
            title: $title,
            description: $description,
        );
    }
}
