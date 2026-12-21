<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Actions;

use Baka\Support\Str;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Kanvas\Connectors\VinSolution\Appointments\AppointmentClient;
use Kanvas\Connectors\VinSolution\Appointments\AppointmentLeadContext;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Session\SessionTokenService;
use Kanvas\Event\Appointments\Actions\RecordAppointmentOutcomeAction;
use Kanvas\Event\Appointments\Enums\OutcomeSourceEnum;
use Kanvas\Event\Appointments\Repositories\AppointmentRepository;
use Kanvas\Event\Events\Actions\CancelEventAction;
use Kanvas\Event\Events\Actions\CreateEventAction;
use Kanvas\Event\Events\Actions\UpdateEventAction;
use Kanvas\Event\Events\DataTransferObject\Event as EventData;
use Kanvas\Event\Events\Enums\EventStatusEnum;
use Kanvas\Event\Events\Enums\EventTypeEnum;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Events\Models\EventCategory;
use Kanvas\Event\Events\Models\EventType;
use Kanvas\Event\Support\Setup;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * Mirrors the lead's VinSolutions appointments as Kanvas Events linked to the lead, which is where the
 * agent reads them. The list carries each appointment's status, so a cancellation is read off the list
 * itself. It is the customer's list, whoever the rep: only the appointments of this lead are taken.
 */
class PullAppointmentsAction
{
    public function __construct(
        protected Lead $lead,
        protected ?AppointmentClient $client = null,
        protected ?SessionTokenService $session = null,
        // Reconciliation decides no-shows from this read: one that was skipped must throw there, not
        // come back looking like a customer with no appointments.
        protected bool $strict = false,
    ) {
    }

    /**
     * @return array<string, Event> keyed by VinSolutions appointment id
     */
    public function execute(): array
    {
        $company = $this->lead->company;

        // Runs on every lead sync, so a company with no session stored is skipped without a log line.
        if (Str::trimToNull((string) $company->get(ConfigurationEnum::SESSION_COOKIES->value)) === null) {
            return $this->skipped(new ValidationException('The company has no VinSolutions session stored'));
        }

        try {
            $context = AppointmentLeadContext::fromLead($this->lead);
        } catch (ValidationException $e) {
            return $this->skipped($e);
        }

        $client = $this->client ?? new AppointmentClient();
        $session = $this->session ?? new SessionTokenService($this->lead->app, $company);

        try {
            $items = $session->withAccessToken(
                fn (string $token): array => $client->listAppointments(
                    $token,
                    (int) $context->dealerId,
                    (int) $context->customerId,
                    failIfUnreadable: $this->strict
                )
            );
        } catch (ValidationException $e) {
            // A dead session stays dead until its cookies are replaced: warn, don't report every sync.
            Log::warning('VinSolutions appointment sync skipped: appointments could not be read', [
                'company_id' => $company->getId(),
                'lead_id' => $this->lead->getId(),
                'error' => $e->getMessage(),
            ]);

            return $this->skipped($e);
        }

        if ($items === []) {
            return [];
        }

        $user = $context->assignedUser;
        $this->ensureEventSetup($user);
        $synced = [];
        $notApplied = [];

        foreach ($items as $item) {
            $id = (string) ($item['id'] ?? '');

            // An appointment of another of the customer's leads is followed only where it is already
            // mirrored: it is never created or taken as a booking of this lead.
            if (! $this->isOfThisLead($item, $context->leadId) && ($id === '' || $this->findEvent($id) === null)) {
                continue;
            }

            // A cancellation needs no start time to be applied.
            if ($id === '' || (! $this->isCancelled($item) && empty($item['startTimeUtc']))) {
                $notApplied[] = $id === '' ? '(no id)' : $id;

                continue;
            }

            try {
                $event = $this->applyItem($item, $id, $user);
            } catch (ValidationException $e) {
                Log::warning('VinSolutions appointment skipped', [
                    'lead_id' => $this->lead->getId(),
                    'appointment_id' => $id,
                    'reason' => $e->getMessage(),
                ]);
                $notApplied[] = $id;

                continue;
            }

            if ($event !== null) {
                $this->takeCrmOutcome($item, $event);
                $synced[$id] = $event;
            }
        }

        // The Event of an appointment that was not applied still shows what the CRM has since changed.
        if ($this->strict && $notApplied !== []) {
            throw new ValidationException('VinSolutions appointments not applied: ' . implode(', ', $notApplied));
        }

        return $synced;
    }

    /**
     * @return array{}
     */
    private function skipped(ValidationException $reason): array
    {
        if ($this->strict) {
            throw $reason;
        }

        return [];
    }

    /**
     * A rep who marked the appointment shown or missed in the CRM decided it: reconciliation takes that
     * and does not check the visit log. An Event already decided keeps its outcome.
     */
    protected function takeCrmOutcome(array $item, Event $event): void
    {
        $status = match (strtoupper((string) ($item['status'] ?? ''))) {
            'COMPLETED', '1' => EventStatusEnum::COMPLETED,
            'MISSED', '2' => EventStatusEnum::MISSED,
            default => null,
        };

        if ($status === null || $this->isDecided($event)) {
            return;
        }

        new RecordAppointmentOutcomeAction($event, $status, OutcomeSourceEnum::CRM_STATUS)->execute();
    }

    /**
     * A returning customer's list carries the appointments of their earlier leads too. One that names
     * no lead is the customer's, so it is this lead's as much as any.
     */
    private function isOfThisLead(mixed $item, string $leadId): bool
    {
        $itemLeadId = is_array($item) ? ($item['lead']['id'] ?? null) : null;

        return empty($itemLeadId) || (string) $itemLeadId === $leadId;
    }

    private function isCancelled(mixed $item): bool
    {
        return is_array($item) && strtoupper((string) ($item['status'] ?? '')) === 'CANCELLED';
    }

    private function isDecided(Event $event): bool
    {
        return EventStatusEnum::tryFrom((string) $event->eventStatus?->name)?->isFinished() ?? false;
    }

    protected function applyItem(array $item, string $id, UserInterface $user): ?Event
    {
        $event = $this->findEvent($id) ?? $this->adoptBookedHere($item, $id);

        if ($this->isCancelled($item)) {
            // A cancellation that arrives after the outcome does not undo it.
            if ($event !== null && ! $this->isDecided($event)) {
                $this->cancel($event);
            }

            return $event;
        }

        $start = Carbon::parse($item['startTimeUtc'])->utc();
        $end = empty($item['endTimeUtc'])
            ? $start->copy()->addMinutes(ConfigurationEnum::appointmentDurationMinutes($this->lead->company))
            : Carbon::parse($item['endTimeUtc'])->utc();

        if ($event !== null) {
            $this->reschedule($event, $start, $end);

            return $event;
        }

        return $this->createEvent(
            $item,
            $id,
            $start,
            $end,
            $user
        );
    }

    /**
     * By the stored appointment id, not through the lead's `event_resources`: an Event booked from Kanvas
     * can carry the lead only as its primary resource, and would be mirrored a second time.
     */
    protected function findEvent(string $appointmentId): ?Event
    {
        /** @var Event|null */
        return Event::getByCustomFieldTransactionSafe(
            CustomFieldEnum::APPOINTMENT_ID->value,
            $appointmentId,
            $this->lead->company
        );
    }

    /**
     * A rep enters in the CRM the appointment the agent already booked here: one appointment, two
     * records. Taking the Event as that appointment keeps the pull from mirroring a second one, and lets
     * a cancellation or an outcome set in the CRM reach it.
     */
    protected function adoptBookedHere(array $item, string $id): ?Event
    {
        if (empty($item['startTimeUtc'])) {
            return null;
        }

        $event = AppointmentRepository::openStartingAt($this->lead, Carbon::parse($item['startTimeUtc'])->utc())
            ->first(fn (Event $event): bool => empty($event->get(CustomFieldEnum::APPOINTMENT_ID->value)));

        $event?->set(CustomFieldEnum::APPOINTMENT_ID->value, $id);

        return $event;
    }

    protected function createEvent(
        array $item,
        string $id,
        Carbon $start,
        Carbon $end,
        UserInterface $user
    ): Event {
        $app = $this->lead->app;
        $company = $this->lead->company;

        $data = [
            'name' => Str::trimToNull($item['description'] ?? null) ?? EventTypeEnum::APPOINTMENT->value,
            'description' => (string) ($item['purpose'] ?? EventTypeEnum::APPOINTMENT->value),
            'slug' => 'vinsolution-appointment-' . $id,
            'resource' => $this->lead,
            'dates' => [$this->dateRow($start, $end)],
            'start_at' => $start->toIso8601String(),
            'end_at' => $end->toIso8601String(),
            'resources' => [
                [
                    'resources_id' => $this->lead->getId(),
                    'resources_type' => 'lead',
                ],
            ],
        ];

        $type = EventType::fromApp($app)
            ->fromCompany($company)
            ->where('name', EventTypeEnum::APPOINTMENT->value)
            ->first();

        if ($type !== null) {
            $data['type_id'] = $type->getId();
        }

        // Workflows off: the Event `created` rule would push this very appointment back to VinSolutions.
        $event = new CreateEventAction(EventData::from($app, $user, $company, $data))
            ->disableWorkflow()
            ->withoutNotifications()
            ->execute();

        $event->set(CustomFieldEnum::APPOINTMENT_ID->value, $id);

        return $event;
    }

    protected function reschedule(Event $event, Carbon $start, Carbon $end): void
    {
        $version = $event->latestVersion();
        $unchanged = $version?->start_at?->equalTo($start) && $version->end_at?->equalTo($end);

        if ($version === null || $unchanged) {
            return;
        }

        new UpdateEventAction(
            $version,
            [
                'start_at' => $start,
                'end_at' => $end,
                'dates' => [$this->dateRow($start, $end)],
            ]
        )->disableWorkflow()->withoutNotifications()->execute();
    }

    protected function cancel(Event $event): void
    {
        $version = $event->latestVersion();

        if ($version === null) {
            return;
        }

        try {
            new CancelEventAction($version)->disableWorkflow()->withoutNotifications()->execute();
        } catch (ValidationException) {
            // already cancelled between the status check and now
        }
    }

    /**
     * Creating an Event needs the company's default category, status and class, which a dealer that
     * never used Events does not have.
     */
    protected function ensureEventSetup(UserInterface $user): void
    {
        $app = $this->lead->app;
        $company = $this->lead->company;

        if (! EventCategory::fromApp($app)->fromCompany($company)->where('is_default', 1)->exists()) {
            new Setup($app, $user, $company)->run();
        }
    }

    /**
     * @return array{date: string, start_time: string, end_time: string}
     */
    protected function dateRow(Carbon $start, Carbon $end): array
    {
        $timezone = $this->lead->company->getTimezoneOrUtc();
        $localStart = $start->copy()->setTimezone($timezone);
        $localEnd = $end->copy()->setTimezone($timezone);

        return [
            'date' => $localStart->toDateString(),
            'start_time' => $localStart->format('H:i'),
            'end_time' => $localEnd->format('H:i'),
        ];
    }
}
