<?php

declare(strict_types=1);

namespace Kanvas\Guild\Appointments\Actions;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Event\Appointments\Support\AppointmentReconciliation;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Guild\Appointments\Enums\ConfigurationEnum;
use Kanvas\Guild\Appointments\Notifications\MissedAppointmentNotification;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Repositories\UsersRepository;

/**
 * Sent once per appointment. Its time starts the clock the agent's reschedule message waits on, so it
 * is stamped even when there is nobody to email.
 */
class NotifyMissedAppointmentAction
{
    public function __construct(
        protected Event $appointment,
        protected Lead|People $attendee,
    ) {
    }

    public function execute(): void
    {
        $recipients = $this->recipients();

        if ($recipients->isEmpty()) {
            Log::warning('Missed appointment has nobody to notify', [
                'event_id' => $this->appointment->getId(),
                'attendee' => $this->attendee::class . ':' . $this->attendee->getId(),
            ]);
        } else {
            $this->send($recipients);
        }

        AppointmentReconciliation::of($this->appointment)->recordOwnerNotified();
    }

    /**
     * @param Collection<int, Users> $recipients
     */
    private function send(Collection $recipients): void
    {
        $app = $this->attendee->app;
        $company = $this->attendee->company;
        $agent = Agent::forNewLeads($app, $company);
        // The email only says the agent will write when there is an agent and a lead for it to write on.
        $willReschedule = $agent !== null && RescheduleMissedAppointmentAction::leadFor($this->attendee) !== null;

        MissedAppointmentNotification::ensureTemplate();

        $data = [
            'app' => $app,
            'company' => $company,
            'customer_name' => $this->customerName(),
            'appointment_at' => self::localStartTime($this->appointment),
            'company_name' => (string) $company->name,
            'agent_name' => $agent?->firstName() ?? 'Our assistant',
            'reschedule_after_hours' => $willReschedule ? ConfigurationEnum::RESCHEDULE_AFTER_HOURS : null,
        ];

        $recipients->each(
            fn (Users $recipient) => $recipient->notify(new MissedAppointmentNotification($this->attendee, $data))
        );
    }

    /**
     * The time as the dealer and the customer read it, for the email and the agent's message.
     */
    public static function localStartTime(Event $appointment): string
    {
        return $appointment->startsAt()
            ->copy()
            ->setTimezone($appointment->company->getTimezone() ?? 'UTC')
            ->format('l, F j \a\t g:i A');
    }

    /**
     * A lead has an owner. A person has none, so their miss goes to whoever the company gave the
     * MissedAppointmentReport role, and to the company's owner while nobody holds it.
     *
     * @return Collection<int, Users>
     */
    private function recipients(): Collection
    {
        if ($this->attendee instanceof Lead) {
            return new Collection(array_filter([$this->attendee->owner ?? $this->attendee->user]));
        }

        $company = $this->attendee->company;

        try {
            $holders = UsersRepository::getActiveCompanyAppUsersByRole(
                $company,
                $this->attendee->app,
                RolesEnums::MISSED_APPOINTMENT_REPORT->value
            )->get();
        } catch (ModelNotFoundException) {
            // The role was never created for this app (`kanvas:create-role`).
            $holders = new Collection();
        }

        return $holders->isNotEmpty() ? $holders : new Collection(array_filter([$company->user]));
    }

    private function customerName(): string
    {
        return $this->attendee instanceof Lead
            ? (string) ($this->attendee->people?->name ?? $this->attendee->title)
            : (string) $this->attendee->name;
    }
}
