<?php

declare(strict_types=1);

namespace Kanvas\Guild\Appointments\Actions;

use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Event\Appointments\Enums\ConfigurationEnum as ReconciliationConfigurationEnum;
use Kanvas\Event\Appointments\Enums\OutreachEnum;
use Kanvas\Event\Appointments\Repositories\AppointmentRepository;
use Kanvas\Event\Appointments\Support\AppointmentReconciliation;
use Kanvas\Guild\Appointments\Enums\ConfigurationEnum;
use Throwable;

/**
 * What sales does about the appointments the Event domain marked Missed: someone at the company is
 * emailed, and a day later the agent asks the customer to reschedule. Each step reads the Event, so a
 * run that dies halfway is finished by the next one and nothing happens twice.
 */
class FollowUpMissedAppointmentsAction
{
    /** @var array<string, int> */
    private array $counts = [
        'notified' => 0,
        'outreach_sent' => 0,
        'outreach_skipped' => 0,
    ];

    public function __construct(
        protected Apps $app,
        protected Companies $company,
    ) {
    }

    /**
     * @return array<string, int>
     */
    public function execute(): array
    {
        $now = now();
        $localNow = $now->copy()->setTimezone($this->company->getTimezone() ?? 'UTC');
        $today = $localNow->copy()->startOfDay();

        if ($localNow->hour >= ConfigurationEnum::notifyHour($this->company)) {
            $this->notify($today);
        }

        $this->reschedule($now, $today);

        return $this->counts;
    }

    private function notify(Carbon $today): void
    {
        $missed = AppointmentRepository::missedBetween(
            $this->app,
            $this->company,
            $today->copy()->subDays(ReconciliationConfigurationEnum::RECONCILE_WITHIN_DAYS),
            $today
        );

        foreach ($missed as $event) {
            $state = AppointmentReconciliation::of($event);
            $attendee = AppointmentRepository::attendeeOf($event);

            if ($attendee === null || $state->ownerNotifiedAt() !== null || $state->outreach() !== null) {
                continue;
            }

            try {
                new NotifyMissedAppointmentAction($event, $attendee)->execute();
                $this->counts['notified']++;
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    private function reschedule(Carbon $now, Carbon $today): void
    {
        $due = $now->copy()->subHours(ConfigurationEnum::RESCHEDULE_AFTER_HOURS);
        $missed = AppointmentRepository::missedBetween(
            $this->app,
            $this->company,
            $today->copy()->subDays(ConfigurationEnum::FOLLOW_UP_WITHIN_DAYS),
            $today
        );

        foreach ($missed as $event) {
            $state = AppointmentReconciliation::of($event);
            $notifiedAt = $state->ownerNotifiedAt();

            if ($notifiedAt === null || $notifiedAt->gt($due) || $state->outreach() !== null) {
                continue;
            }

            try {
                $outcome = new RescheduleMissedAppointmentAction(
                    $event,
                    AppointmentRepository::attendeeOf($event)
                )->execute();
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
}
