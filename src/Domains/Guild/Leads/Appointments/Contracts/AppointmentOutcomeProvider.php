<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Appointments\Contracts;

use Baka\Contracts\AppInterface;
use Carbon\CarbonInterface;
use Kanvas\Companies\Models\Companies;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Guild\Leads\Appointments\DataTransferObject\ShowroomVisit;
use Kanvas\Guild\Leads\Appointments\Exceptions\AppointmentOutcomeUnavailableException;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * What reconciliation needs from a CRM whose appointments its pull mirrors as Events on the lead. The
 * connector implements it and hands it to ReconcileLeadAppointmentsAction from its own job.
 */
interface AppointmentOutcomeProvider
{
    /**
     * The Event custom field holding the CRM's appointment id: how the job finds this CRM's appointments.
     */
    public function appointmentIdField(): string;

    /**
     * Re-pulls the lead's appointments onto their Events: a reschedule or cancel made in the CRM since
     * the last sync, or an outcome a rep already set.
     */
    public function refresh(Lead $lead): void;

    /**
     * Every showroom visit the company's CRM logged between the two instants.
     *
     * @return list<ShowroomVisit>
     * @throws AppointmentOutcomeUnavailableException when the CRM could not be read completely
     */
    public function showroomVisits(
        AppInterface $app,
        Companies $company,
        CarbonInterface $from,
        CarbonInterface $to
    ): array;

    /**
     * The lead as a visit row would name it, or null when the lead is not linked to the CRM.
     */
    public function visitorOf(Lead $lead): ?ShowroomVisit;

    public function markShown(Event $appointment): void;

    public function markMissed(Event $appointment): void;
}
