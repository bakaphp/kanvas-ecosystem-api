<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Appointments\Actions;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Event\Events\Enums\EventStatusEnum;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Guild\Leads\Appointments\Contracts\AppointmentOutcomeProvider;
use Kanvas\Guild\Leads\Appointments\DataTransferObject\ShowroomVisit;
use Kanvas\Guild\Leads\Appointments\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Appointments\Enums\OutcomeSourceEnum;
use Kanvas\Guild\Leads\Appointments\Enums\OutreachEnum;
use Kanvas\Guild\Leads\Appointments\Exceptions\AppointmentOutcomeUnavailableException;
use Kanvas\Guild\Leads\Appointments\Support\AppointmentReconciliation;
use Kanvas\Guild\Leads\Models\Lead;
use Throwable;

/**
 * One company's pass over the appointment Events its CRM pulls mirror on the leads: decide every one
 * whose local day has ended, email the owner of each missed one, and a day later have the agent ask
 * the customer to reschedule. Each step reads the Event, so a run that dies halfway is finished by the
 * next one and nothing happens twice.
 */
class ReconcileLeadAppointmentsAction
{
    /** @var array<string, int> */
    private array $counts = [
        'shown' => 0,
        'missed' => 0,
        'unchecked' => 0,
        'unreconcilable' => 0,
        'notified' => 0,
        'outreach_sent' => 0,
        'outreach_skipped' => 0,
    ];

    public function __construct(
        protected Apps $app,
        protected Companies $company,
        protected AppointmentOutcomeProvider $provider,
    ) {
    }

    /**
     * @return array<string, int>
     */
    public function execute(): array
    {
        $now = now();
        $today = $now->copy()->setTimezone($this->timezone())->startOfDay();

        $this->retryWriteBacks($today);
        $this->reconcile($today);
        $this->notifyMissed($now, $today);
        $this->rescheduleMissed($now, $today);

        return $this->counts;
    }

    private function reconcile(Carbon $today): void
    {
        $from = $today->copy()->subDays(ConfigurationEnum::RECONCILE_WITHIN_DAYS);

        $decided = array_column(EventStatusEnum::finished(), 'value');

        $ended = fn (): Collection => $this->appointments(
            $from,
            $today,
            fn (Builder $events) => $events->whereDoesntHave(
                'eventStatus',
                fn (Builder $status) => $status->whereIn('name', $decided)
            )
        )->reject(fn (Event $event): bool => AppointmentReconciliation::of($event)->isUnreconcilable());

        $leads = [];
        $stale = [];

        foreach ($ended() as $event) {
            $lead = $this->leadOf($event);

            if ($lead === null || isset($leads[$lead->getId()])) {
                continue;
            }

            $leads[$lead->getId()] = $lead;

            try {
                $this->provider->refresh($lead);
            } catch (Throwable $e) {
                // A move or cancel made in the CRM may be what the failed refresh did not bring back.
                $stale[$lead->getId()] = true;
                Log::warning('Appointment reconciliation: lead refresh failed', [
                    'lead_id' => $lead->getId(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Read again: the refresh moved, cancelled or settled some of them.
        $byDay = $ended()->groupBy(fn (Event $event): string => $this->localDay($event));

        foreach ($byDay as $day => $events) {
            $dayStart = Carbon::parse($day, $this->timezone())->startOfDay();

            try {
                $visits = $this->provider->showroomVisits(
                    $this->app,
                    $this->company,
                    $dayStart->copy()->utc(),
                    $dayStart->copy()->endOfDay()->utc()
                );
            } catch (AppointmentOutcomeUnavailableException $e) {
                Log::warning('Appointment reconciliation: showroom visits unavailable', [
                    'company_id' => $this->company->getId(),
                    'day' => $day,
                    'error' => $e->getMessage(),
                ]);
                $events->each(fn (Event $event) => $this->leaveUnchecked($event, $day));

                continue;
            }

            foreach ($events as $event) {
                $lead = $this->leadOf($event);
                $visitor = $lead !== null && ! isset($stale[$lead->getId()]) ? $this->provider->visitorOf($lead) : null;

                if ($visitor === null) {
                    $this->leaveUnchecked($event, $day);

                    continue;
                }

                $shown = array_any($visits, fn (ShowroomVisit $visit): bool => $visit->isSameVisitorAs($visitor));

                $this->settle($event, $shown ? EventStatusEnum::COMPLETED : EventStatusEnum::MISSED, $day);
            }
        }
    }

    private function settle(Event $event, EventStatusEnum $status, string $day): void
    {
        $version = $event->latestVersion();

        // A pull moved it to another day while that day's visit log was being read.
        if ($version === null || $this->localDay($event) !== $day) {
            return;
        }

        $writesBack = ConfigurationEnum::writesBack($this->company);

        // Before the status, not after: retryWriteBacks() is the only thing that returns to a decided
        // Event, so a run that dies right after deciding one must already have left this behind.
        if ($writesBack) {
            AppointmentReconciliation::of($event)->recordWriteBack(pending: true);
        }

        $decided = new RecordAppointmentOutcomeAction(
            $event,
            $status,
            OutcomeSourceEnum::VISIT,
            $version
        )->execute();

        // Decided or moved since this run read it (a rep's outcome came in with a pull): that stands.
        if (! $decided) {
            if ($writesBack) {
                AppointmentReconciliation::of($event)->recordWriteBack(pending: false);
            }

            return;
        }

        AppointmentReconciliation::of($event)->recordCheck();
        $this->counts[$status === EventStatusEnum::COMPLETED ? 'shown' : 'missed']++;

        if (! $writesBack) {
            return;
        }

        try {
            $this->writeBack($event, $status);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function writeBack(Event $event, EventStatusEnum $status): void
    {
        $status === EventStatusEnum::COMPLETED
            ? $this->provider->markShown($event)
            : $this->provider->markMissed($event);

        AppointmentReconciliation::of($event)->recordWriteBack(pending: false);
    }

    /**
     * A decided Event is never read by reconcile() again, so an outcome the CRM did not take is sent
     * again here, for as long as the appointment stays inside the reconcile window.
     */
    private function retryWriteBacks(Carbon $today): void
    {
        if (! ConfigurationEnum::writesBack($this->company)) {
            return;
        }

        $outcomes = [EventStatusEnum::COMPLETED->value, EventStatusEnum::MISSED->value];
        $decided = $this->appointments(
            $today->copy()->subDays(ConfigurationEnum::RECONCILE_WITHIN_DAYS),
            $today,
            fn (Builder $events) => $events->whereHas(
                'eventStatus',
                fn (Builder $status) => $status->whereIn('name', $outcomes)
            )
        );

        foreach ($decided as $event) {
            $state = AppointmentReconciliation::of($event);

            if (! $state->isWriteBackPending()) {
                continue;
            }

            // Marked pending by a run that died before deciding it; the CRM's own outcome came in since.
            if ($state->outcomeSource() === OutcomeSourceEnum::CRM_STATUS) {
                $state->recordWriteBack(pending: false);

                continue;
            }

            try {
                $this->writeBack($event, EventStatusEnum::from($event->eventStatus->name));
            } catch (Throwable $e) {
                // The first failure was reported; an hourly repeat of it is not news.
                Log::warning('Appointment reconciliation: outcome still not written to the CRM', [
                    'event_id' => $event->getId(),
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * An unread CRM is never a no-show. Two days on, the appointment is flagged so the gap shows in a
     * count instead of in a customer nobody called.
     */
    private function leaveUnchecked(Event $event, string $day): void
    {
        $dayEnded = Carbon::parse($day, $this->timezone())->endOfDay();
        $giveUp = $dayEnded->addHours(ConfigurationEnum::UNRECONCILABLE_AFTER_HOURS)->isPast();

        AppointmentReconciliation::of($event)->recordCheck(unreconcilable: $giveUp);
        $this->counts[$giveUp ? 'unreconcilable' : 'unchecked']++;

        if ($giveUp) {
            Log::warning('Appointment could not be reconciled', [
                'company_id' => $this->company->getId(),
                'event_id' => $event->getId(),
            ]);
        }
    }

    private function notifyMissed(Carbon $now, Carbon $today): void
    {
        if ($now->copy()->setTimezone($this->timezone())->hour < ConfigurationEnum::notifyHour($this->company)) {
            return;
        }

        $missed = $this->missed($today->copy()->subDays(ConfigurationEnum::RECONCILE_WITHIN_DAYS), $today);

        foreach ($missed as $event) {
            $state = AppointmentReconciliation::of($event);

            if ($state->ownerNotifiedAt() !== null || $state->outreach() !== null) {
                continue;
            }

            $lead = $this->leadOf($event);

            if ($lead === null) {
                $state->recordOutreach(OutreachEnum::SKIPPED, 'lead_gone');
                $this->counts['outreach_skipped']++;

                continue;
            }

            try {
                new NotifyMissedAppointmentAction($event, $lead)->execute();
                $this->counts['notified']++;
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    private function rescheduleMissed(Carbon $now, Carbon $today): void
    {
        $due = $now->copy()->subHours(ConfigurationEnum::RESCHEDULE_AFTER_HOURS);
        $missed = $this->missed($today->copy()->subDays(ConfigurationEnum::FOLLOW_UP_WITHIN_DAYS), $today);

        foreach ($missed as $event) {
            $state = AppointmentReconciliation::of($event);
            $notifiedAt = $state->ownerNotifiedAt();

            if ($notifiedAt === null || $notifiedAt->gt($due) || $state->outreach() !== null) {
                continue;
            }

            try {
                $outcome = new RescheduleMissedAppointmentAction($event, $this->leadOf($event))->execute();
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            match ($outcome) {
                OutreachEnum::SENT => $this->counts['outreach_sent']++,
                OutreachEnum::SKIPPED => $this->counts['outreach_skipped']++,
                null => null,
            };
        }
    }

    /**
     * @return Collection<int, Event>
     */
    private function missed(Carbon $from, Carbon $to): Collection
    {
        return $this->appointments(
            $from,
            $to,
            fn (Builder $events) => $events->whereHas(
                'eventStatus',
                fn (Builder $status) => $status->where('name', EventStatusEnum::MISSED->value)
            )
        );
    }

    /**
     * The company's Events carrying this CRM's appointment id that start between two local midnights.
     *
     * @param Closure(Builder): mixed $constrain
     *
     * @return Collection<int, Event>
     */
    private function appointments(Carbon $from, Carbon $to, Closure $constrain): Collection
    {
        $idField = $this->provider->appointmentIdField();

        return Event::getByCustomFieldBuilderTransactionSafe($idField, null, $this->company)
            ->fromApp($this->app)
            ->notDeleted()
            ->tap($constrain)
            ->whereHas(
                'versions',
                fn (Builder $version) => $version
                    ->where('start_at', '>=', $from->copy()->utc())
                    ->where('start_at', '<', $to->copy()->utc())
            )
            ->get()
            // The query takes an Event on any of its versions; the appointment's day is its latest one.
            ->filter(function (Event $event) use ($from, $to): bool {
                $start = $event->startsAt();

                return $start !== null && $start->gte($from) && $start->lt($to);
            })
            ->values();
    }

    private function leadOf(Event $event): ?Lead
    {
        $lead = $event->linkedResource(Lead::class);

        return $lead instanceof Lead ? $lead : null;
    }

    private function localDay(Event $event): string
    {
        return $event->startsAt()->copy()->setTimezone($this->timezone())->toDateString();
    }

    private function timezone(): string
    {
        return $this->company->getTimezone() ?? 'UTC';
    }
}
