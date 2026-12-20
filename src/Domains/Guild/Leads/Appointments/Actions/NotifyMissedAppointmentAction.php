<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Appointments\Actions;

use Illuminate\Support\Facades\Log;
use Kanvas\Guild\Leads\Appointments\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Appointments\Models\LeadAppointment;
use Kanvas\Guild\Leads\Appointments\Notifications\MissedAppointmentNotification;
use Kanvas\Intelligence\Agents\Models\Agent;

/**
 * Sent once per appointment. Its time starts the clock the agent's reschedule message waits on, so it
 * is stamped even when the lead has nobody to email.
 */
class NotifyMissedAppointmentAction
{
    public function __construct(
        protected LeadAppointment $appointment,
    ) {
    }

    public function execute(): void
    {
        $lead = $this->appointment->lead;
        $company = $lead->company;
        $recipient = $lead->owner ?? $lead->user;

        if ($recipient !== null) {
            MissedAppointmentNotification::ensureTemplate();

            $recipient->notify(new MissedAppointmentNotification($lead, [
                'app' => $lead->app,
                'company' => $company,
                'customer_name' => $lead->people?->name ?? $lead->title,
                'appointment_at' => $this->appointment->localStartTime(),
                'company_name' => (string) $company->name,
                'agent_name' => Agent::forNewLeads($lead->app, $company)?->firstName() ?? 'Our assistant',
                'reschedule_after_hours' => ConfigurationEnum::RESCHEDULE_AFTER_HOURS,
            ]));
        } else {
            Log::warning('Missed appointment has no lead owner to notify', [
                'lead_appointment_id' => $this->appointment->getId(),
                'lead_id' => $lead->getId(),
            ]);
        }

        $this->appointment->owner_notified_at = now();
        $this->appointment->save();
    }
}
