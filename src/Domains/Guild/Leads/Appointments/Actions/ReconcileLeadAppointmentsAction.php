<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Appointments\Actions;

use Baka\Support\AllowedClass;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Appointments\Contracts\AppointmentOutcomeProvider;
use Kanvas\Guild\Leads\Appointments\DataTransferObject\ShowroomVisit;
use Kanvas\Guild\Leads\Appointments\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Appointments\Enums\LeadAppointmentStatusEnum;
use Kanvas\Guild\Leads\Appointments\Enums\OutcomeSourceEnum;
use Kanvas\Guild\Leads\Appointments\Enums\OutreachEnum;
use Kanvas\Guild\Leads\Appointments\Exceptions\AppointmentOutcomeUnavailableException;
use Kanvas\Guild\Leads\Appointments\Models\LeadAppointment;
use Throwable;

/**
 * One company's pass: decide every appointment whose local day has ended, email the owner of each
 * missed one, and a day later have the agent ask the customer to reschedule. Each step reads the row,
 * so a run that dies halfway is finished by the next one and nothing happens twice.
 */
class ReconcileLeadAppointmentsAction
{
    /**
     * An appointment first seen as missed long after its day (a first sync, the backfill) is history:
     * nobody is emailed and the customer is not written to about it.
     */
    private const int FOLLOW_UP_WITHIN_DAYS = 3;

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

    /**
     * @param AppointmentOutcomeProvider|null $provider used for every row instead of the configured one
     */
    public function __construct(
        protected Apps $app,
        protected Companies $company,
        protected ?AppointmentOutcomeProvider $provider = null,
    ) {
    }

    /**
     * @return array<string, int>
     */
    public function execute(): array
    {
        $now = now();
        $today = $now->copy()->setTimezone($this->timezone())->toDateString();

        $providerKeys = $this->rows()
            ->withStatus(LeadAppointmentStatusEnum::PENDING)
            ->where('local_date', '<', $today)
            ->distinct()
            ->pluck('provider');

        foreach ($providerKeys as $providerKey) {
            $provider = $this->providerFor($providerKey);

            if ($provider === null) {
                continue;
            }

            $this->reconcile($provider, $providerKey, $today);
        }

        $this->notifyMissed($now, $today);
        $this->rescheduleMissed($now);

        return $this->counts;
    }

    private function reconcile(AppointmentOutcomeProvider $provider, string $providerKey, string $today): void
    {
        $ended = fn (): Collection => $this->rows()
            ->with('lead')
            ->where('provider', $providerKey)
            ->withStatus(LeadAppointmentStatusEnum::PENDING)
            ->where('local_date', '<', $today)
            ->get();

        $stale = [];

        foreach ($ended()->pluck('lead')->filter()->unique('id') as $lead) {
            try {
                $provider->refresh($lead);
            } catch (Throwable $e) {
                // A move or cancel made in the CRM may be what the failed refresh did not bring back.
                $stale[$lead->getId()] = true;
                Log::warning('Appointment reconciliation: lead refresh failed', [
                    'lead_id' => $lead->getId(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $byDay = $ended()->groupBy(fn (LeadAppointment $row): string => $row->local_date->toDateString());

        foreach ($byDay as $day => $rows) {
            $from = Carbon::parse($day, $this->timezone())->startOfDay();

            try {
                $visits = $provider->showroomVisits(
                    $this->app,
                    $this->company,
                    $from->copy()->utc(),
                    $from->copy()->endOfDay()->utc()
                );
            } catch (AppointmentOutcomeUnavailableException $e) {
                Log::warning('Appointment reconciliation: showroom visits unavailable', [
                    'company_id' => $this->company->getId(),
                    'day' => $day,
                    'error' => $e->getMessage(),
                ]);
                $rows->each(fn (LeadAppointment $row) => $this->leaveUnchecked($row));

                continue;
            }

            foreach ($rows as $row) {
                $visitor = $row->lead !== null ? $provider->visitorOf($row->lead) : null;

                if ($visitor === null || isset($stale[$row->leads_id])) {
                    $this->leaveUnchecked($row);

                    continue;
                }

                $shown = array_any($visits, fn (ShowroomVisit $visit): bool => $visit->isSameVisitorAs($visitor));

                $this->settle(
                    $row,
                    $shown ? LeadAppointmentStatusEnum::SHOWN : LeadAppointmentStatusEnum::MISSED,
                    $provider
                );
            }
        }
    }

    private function settle(
        LeadAppointment $row,
        LeadAppointmentStatusEnum $status,
        AppointmentOutcomeProvider $provider
    ): void {
        $row->status = $status;
        $row->outcome_source = OutcomeSourceEnum::VISIT;
        $row->reconciled_at = now();
        $row->last_checked_at = now();
        $row->check_attempts++;
        $row->save();

        $this->counts[$status->value]++;
        new MirrorAppointmentOutcomeAction($row)->execute();

        if (! ConfigurationEnum::writesBack($this->company)) {
            return;
        }

        try {
            $status === LeadAppointmentStatusEnum::SHOWN ? $provider->markShown($row) : $provider->markMissed($row);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * An unread CRM is never a no-show. Two days on, the row is flagged so the gap shows in a count
     * instead of in a customer nobody called.
     */
    private function leaveUnchecked(LeadAppointment $row): void
    {
        $row->last_checked_at = now();
        $row->check_attempts++;

        $dayEnded = Carbon::parse($row->local_date->toDateString(), $this->timezone())->endOfDay();

        if ($dayEnded->copy()->addHours(ConfigurationEnum::UNRECONCILABLE_AFTER_HOURS)->isPast()) {
            $row->status = LeadAppointmentStatusEnum::UNRECONCILABLE;
            $this->counts['unreconcilable']++;

            Log::warning('Appointment could not be reconciled', [
                'company_id' => $this->company->getId(),
                'lead_appointment_id' => $row->getId(),
                'lead_id' => $row->leads_id,
            ]);
        } else {
            $this->counts['unchecked']++;
        }

        $row->save();
    }

    private function notifyMissed(Carbon $now, string $today): void
    {
        if ($now->copy()->setTimezone($this->timezone())->hour < ConfigurationEnum::notifyHour($this->company)) {
            return;
        }

        $oldest = Carbon::parse($today)->subDays(self::FOLLOW_UP_WITHIN_DAYS)->toDateString();

        $rows = $this->rows()
            ->with('lead')
            ->withStatus(LeadAppointmentStatusEnum::MISSED)
            ->whereNull('owner_notified_at')
            ->whereNull('outreach')
            ->get();

        foreach ($rows as $row) {
            if ($row->local_date->toDateString() < $oldest || $row->lead === null) {
                $row->outreach = OutreachEnum::SKIPPED;
                $row->outreach_reason = $row->lead === null ? 'lead_gone' : 'too_old';
                $row->outreach_at = now();
                $row->save();
                $this->counts['outreach_skipped']++;

                continue;
            }

            try {
                new NotifyMissedAppointmentAction($row)->execute();
                $this->counts['notified']++;
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    private function rescheduleMissed(Carbon $now): void
    {
        $rows = $this->rows()
            ->with('lead')
            ->withStatus(LeadAppointmentStatusEnum::MISSED)
            ->whereNull('outreach')
            ->where('owner_notified_at', '<=', $now->copy()->subHours(ConfigurationEnum::RESCHEDULE_AFTER_HOURS))
            ->get();

        foreach ($rows as $row) {
            try {
                $outcome = new RescheduleMissedAppointmentAction($row)->execute();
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

    private function providerFor(string $providerKey): ?AppointmentOutcomeProvider
    {
        if ($this->provider !== null) {
            return $this->provider;
        }

        $class = AllowedClass::resolve(
            config('lead_appointments.providers.' . $providerKey),
            AppointmentOutcomeProvider::class
        );

        return $class !== null ? new $class() : null;
    }

    private function rows(): Builder
    {
        return LeadAppointment::query()
            ->where('apps_id', $this->app->getId())
            ->where('companies_id', $this->company->getId())
            ->where('is_deleted', 0);
    }

    private function timezone(): string
    {
        return $this->company->getTimezone() ?? 'UTC';
    }
}
