<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Appointments\Actions;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Guild\Leads\Appointments\Enums\LeadAppointmentStatusEnum;
use Kanvas\Guild\Leads\Appointments\Enums\OutcomeSourceEnum;
use Kanvas\Guild\Leads\Appointments\Models\LeadAppointment;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * The one writer of a lead appointment's row, called by every CRM pull and by our own booking. A row
 * the job already decided keeps its outcome; only a pending one follows the CRM.
 */
class TrackLeadAppointmentAction
{
    public function __construct(
        protected Lead $lead,
        protected string $provider,
        protected string $externalId,
        protected CarbonInterface $startsAt,
        protected ?Event $event = null,
        protected LeadAppointmentStatusEnum $crmStatus = LeadAppointmentStatusEnum::PENDING,
    ) {
    }

    public function execute(): LeadAppointment
    {
        $startsAt = Carbon::instance($this->startsAt)->utc();

        $row = LeadAppointment::query()
            ->where('apps_id', $this->lead->apps_id)
            ->where('companies_id', $this->lead->companies_id)
            ->where('provider', $this->provider)
            ->where('external_id', $this->externalId)
            ->first();

        if ($row === null) {
            $row = new LeadAppointment([
                'apps_id' => $this->lead->apps_id,
                'companies_id' => $this->lead->companies_id,
                'provider' => $this->provider,
                'external_id' => $this->externalId,
                'status' => LeadAppointmentStatusEnum::PENDING,
            ]);
        }

        $gainsEvent = $this->event !== null && (int) $row->events_id !== (int) $this->event->getId();
        $row->leads_id = $this->lead->getId();
        $row->events_id = $this->event?->getId() ?? $row->events_id;

        if ($row->exists && ! $this->followsTheCrm($row)) {
            $row->save();

            if ($gainsEvent && $row->status->isOutcome()) {
                new MirrorAppointmentOutcomeAction($row)->execute();
            }

            return $row;
        }

        $row->starts_at = $startsAt;
        $row->local_date = $startsAt->copy()->setTimezone($this->timezone())->toDateString();
        $row->status = $this->crmStatus;
        $row->outcome_source = $this->crmStatus->isOutcome() ? OutcomeSourceEnum::CRM_STATUS : null;
        $row->reconciled_at = $this->crmStatus->isOutcome() ? now() : null;
        $row->save();

        if ($this->crmStatus->isOutcome()) {
            new MirrorAppointmentOutcomeAction($row)->execute();
        }

        return $row;
    }

    /**
     * A cancelled appointment the CRM shows active again was rebooked under the same id.
     */
    private function followsTheCrm(LeadAppointment $row): bool
    {
        return $row->isPending()
            || ($row->status === LeadAppointmentStatusEnum::CANCELLED
                && $this->crmStatus === LeadAppointmentStatusEnum::PENDING);
    }

    private function timezone(): string
    {
        return $this->lead->company->getTimezone() ?? 'UTC';
    }
}
