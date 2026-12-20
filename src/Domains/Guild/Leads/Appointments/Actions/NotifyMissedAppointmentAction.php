<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Appointments\Actions;

use Illuminate\Support\Facades\Log;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Guild\Leads\Appointments\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Appointments\Notifications\MissedAppointmentNotification;
use Kanvas\Guild\Leads\Appointments\Support\AppointmentReconciliation;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;

/**
 * Sent once per appointment. Its time starts the clock the agent's reschedule message waits on, so it
 * is stamped even when the lead has nobody to email.
 */
class NotifyMissedAppointmentAction
{
    public function __construct(
        protected Event $appointment,
        protected Lead $lead,
    ) {
    }

    public function execute(): void
    {
        $company = $this->lead->company;
        $recipient = $this->lead->owner ?? $this->lead->user;

        if ($recipient !== null) {
            MissedAppointmentNotification::ensureTemplate();

            $recipient->notify(new MissedAppointmentNotification($this->lead, [
                'app' => $this->lead->app,
                'company' => $company,
                'customer_name' => $this->lead->people?->name ?? $this->lead->title,
                'appointment_at' => self::localStartTime($this->appointment, $this->lead),
                'company_name' => (string) $company->name,
                'agent_name' => Agent::forNewLeads($this->lead->app, $company)?->firstName() ?? 'Our assistant',
                'reschedule_after_hours' => ConfigurationEnum::RESCHEDULE_AFTER_HOURS,
            ]));
        } else {
            Log::warning('Missed appointment has no lead owner to notify', [
                'event_id' => $this->appointment->getId(),
                'lead_id' => $this->lead->getId(),
            ]);
        }

        AppointmentReconciliation::of($this->appointment)->recordOwnerNotified();
    }

    /**
     * The time as the dealer and the customer read it, for the owner's email and the agent's message.
     */
    public static function localStartTime(Event $appointment, Lead $lead): string
    {
        return $appointment->startsAt()
            ->copy()
            ->setTimezone($lead->company->getTimezone() ?? 'UTC')
            ->format('l, F j \a\t g:i A');
    }
}
