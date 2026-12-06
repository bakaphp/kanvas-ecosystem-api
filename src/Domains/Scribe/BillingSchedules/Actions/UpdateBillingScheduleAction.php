<?php

declare(strict_types=1);

namespace Kanvas\Scribe\BillingSchedules\Actions;

use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\BillingSchedules\DataTransferObject\BillingSchedule as BillingScheduleData;
use Kanvas\Scribe\BillingSchedules\Enums\BillingCadenceEnum;
use Kanvas\Scribe\BillingSchedules\Enums\BillingScheduleStatusEnum;
use Kanvas\Scribe\BillingSchedules\Models\BillingSchedule;
use Kanvas\Scribe\Ledger\Actions\Concerns\LocksDocumentRow;

/**
 * Edits apply to periods not yet billed. Moving the start or the anchor recomputes the next run only
 * while nothing has been billed; after that the schedule keeps its own cadence from the last period.
 *
 * Runs on the schedule's locked row, the one RunBillingScheduleAction bills under, so an edit and a nightly run
 * never interleave and the finished check reads the schedule as it is now.
 */
class UpdateBillingScheduleAction
{
    use LocksDocumentRow;

    public function __construct(
        public readonly BillingSchedule $schedule,
        public readonly BillingScheduleData $data,
    ) {
    }

    public function execute(): BillingSchedule
    {
        $schedule = $this->schedule;

        [$previousStatus, $skippedPeriods] = $this->withRowLocked($schedule, fn (): array => $this->apply($schedule));

        $schedule->emitLedgerEvent(
            eventType: $previousStatus !== $schedule->status
                ? 'scribe.billing_schedule.' . $schedule->status->value
                : 'scribe.billing_schedule.updated',
            payload: [
                'previous_status' => $previousStatus->value,
                'status' => $schedule->status->value,
                'amount_per_period' => $schedule->linesTotal(),
                'next_run_at' => $schedule->next_run_at?->toDateString(),
                'skipped_periods' => $skippedPeriods,
            ],
        );

        return $schedule;
    }

    /**
     * @return array{BillingScheduleStatusEnum, int} the status before the edit and the paused periods skipped
     */
    private function apply(BillingSchedule $schedule): array
    {
        if ($schedule->status === BillingScheduleStatusEnum::FINISHED) {
            throw new ValidationException(
                "Billing schedule {$schedule->getId()} is finished; create a new one instead."
            );
        }

        $this->data->assertValid();

        $previousStatus = $schedule->status;

        $schedule->name = $this->data->name;
        $schedule->currency = $this->data->currency;
        $schedule->cadence = $this->data->cadence;
        $schedule->anchor_day = $this->data->anchor_day;
        $schedule->start_date = $this->data->start_date;
        $schedule->end_date = $this->data->end_date;
        $schedule->net_terms_days = $this->data->net_terms_days;
        $schedule->notes = $this->data->notes;
        $schedule->status = $this->data->status;

        if (! $schedule->runs()->exists()) {
            $schedule->next_run_at = $this->data->firstRunDate();
        }

        $resumed = $previousStatus === BillingScheduleStatusEnum::PAUSED
            && $schedule->status === BillingScheduleStatusEnum::ACTIVE;
        $skippedPeriods = $resumed ? $this->skipPausedPeriods($schedule) : 0;

        $schedule->saveOrFail();
        $schedule->replaceLines($this->data->lines);

        return [$previousStatus, $skippedPeriods];
    }

    /**
     * A pause means the customer is not billed for that time: resuming a recurring schedule moves its next period
     * to the first one on or after today instead of billing the months it was paused. A one-time payment keeps its
     * date, so one that came due while paused is billed on resume rather than never.
     */
    private function skipPausedPeriods(BillingSchedule $schedule): int
    {
        if ($schedule->cadence === BillingCadenceEnum::ONCE || $schedule->next_run_at === null) {
            return 0;
        }

        $today = Carbon::today();
        $next = $schedule->next_run_at->copy();
        $skipped = 0;

        while ($next->lt($today)) {
            $next = $schedule->cadence->nextPeriod($next, $schedule->anchor_day);
            $skipped++;
        }

        $schedule->next_run_at = $next;

        if ($schedule->end_date !== null && $next->gt($schedule->end_date)) {
            $schedule->status = BillingScheduleStatusEnum::FINISHED;
            $schedule->next_run_at = null;
        }

        return $skipped;
    }
}
