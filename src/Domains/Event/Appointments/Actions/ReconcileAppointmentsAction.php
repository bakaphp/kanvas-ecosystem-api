<?php

declare(strict_types=1);

namespace Kanvas\Event\Appointments\Actions;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Event\Appointments\Contracts\AppointmentOutcomeProvider;
use Kanvas\Event\Appointments\DataTransferObject\ShowroomVisit;
use Kanvas\Event\Appointments\Enums\ConfigurationEnum;
use Kanvas\Event\Appointments\Enums\OutcomeSourceEnum;
use Kanvas\Event\Appointments\Exceptions\AppointmentOutcomeUnavailableException;
use Kanvas\Event\Appointments\Repositories\AppointmentRepository;
use Kanvas\Event\Appointments\Support\AppointmentReconciliation;
use Kanvas\Event\Events\Enums\EventStatusEnum;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Throwable;

/**
 * One company's pass over its appointments: every one whose local day has ended becomes Completed or
 * Missed, by whether its attendee came in that day. What a missed one sets off (an email, a message to
 * the customer) belongs to whoever owns the attendee, and reads the status this leaves behind.
 */
class ReconcileAppointmentsAction
{
    /** @var array<string, int> */
    private array $counts = [
        'shown' => 0,
        'missed' => 0,
        'unchecked' => 0,
        'unreconcilable' => 0,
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
        $today = now()->setTimezone($this->timezone())->startOfDay();

        $this->retryWriteBacks($today);
        $this->reconcile($today);

        return $this->counts;
    }

    private function reconcile(Carbon $today): void
    {
        $stale = $this->refreshAttendees($this->undecided($today));

        // Read again: the refresh moved, cancelled or settled some of them.
        $byDay = $this->undecided($today)->groupBy(fn (Event $event): string => $this->localDay($event));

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
                $attendee = AppointmentRepository::attendeeOf($event);
                $isStale = $attendee === null || isset($stale[self::keyOf($attendee)]);
                $visitor = $isStale ? null : $this->provider->visitorOf($attendee);

                if ($visitor === null) {
                    $this->leaveUnchecked($event, $day);

                    continue;
                }

                $shown = array_any($visits, fn (ShowroomVisit $visit): bool => $visit->isSameVisitorAs($visitor));

                $this->settle($event, $shown ? EventStatusEnum::COMPLETED : EventStatusEnum::MISSED, $day);
            }
        }
    }

    /**
     * @return Collection<int, Event>
     */
    private function undecided(Carbon $today): Collection
    {
        return $this->appointments(
            $today,
            fn (Builder $events) => $events->whereStatusNotIn(EventStatusEnum::finished())
        )->reject(
            fn (Event $event): bool => AppointmentReconciliation::of($event)
                ->isUnreconcilableOn($this->localDay($event))
        );
    }

    /**
     * Each attendee once, however many appointments they have.
     *
     * @param Collection<int, Event> $events
     *
     * @return array<string, true> the attendees whose refresh failed, by key
     */
    private function refreshAttendees(Collection $events): array
    {
        $refreshed = [];
        $stale = [];

        foreach ($events as $event) {
            $attendee = AppointmentRepository::attendeeOf($event);
            $key = self::keyOf($attendee);

            if (isset($refreshed[$key])) {
                continue;
            }

            $refreshed[$key] = true;

            try {
                $this->provider->refresh($attendee);
            } catch (Throwable $e) {
                // A move or cancel made in the CRM may be what the failed refresh did not bring back.
                $stale[$key] = true;
                Log::warning('Appointment reconciliation: attendee refresh failed', [
                    'attendee' => $key,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $stale;
    }

    private static function keyOf(Lead|People $attendee): string
    {
        return $attendee::class . ':' . $attendee->getId();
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

        $decided = $this->appointments(
            $today,
            fn (Builder $events) => $events->whereStatusIn([EventStatusEnum::COMPLETED, EventStatusEnum::MISSED])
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

        AppointmentReconciliation::of($event)->recordCheck($giveUp ? $day : null);
        $this->counts[$giveUp ? 'unreconcilable' : 'unchecked']++;

        if ($giveUp) {
            Log::warning('Appointment could not be reconciled', [
                'company_id' => $this->company->getId(),
                'event_id' => $event->getId(),
            ]);
        }
    }

    /**
     * The appointments whose local day ended inside the reconcile window.
     *
     * @return Collection<int, Event>
     */
    private function appointments(Carbon $today, Closure $constrain): Collection
    {
        return AppointmentRepository::startingBetween(
            $this->app,
            $this->company,
            $today->copy()->subDays(ConfigurationEnum::RECONCILE_WITHIN_DAYS),
            $today,
            $constrain
        );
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
