<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Appointments\Contracts;

use Baka\Contracts\AppInterface;
use Carbon\CarbonInterface;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Appointments\DataTransferObject\ShowroomVisit;
use Kanvas\Guild\Leads\Appointments\Exceptions\AppointmentOutcomeUnavailableException;
use Kanvas\Guild\Leads\Appointments\Models\LeadAppointment;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * What the reconcile job needs from the CRM that owns a lead's appointments. Mapped by the row's
 * `provider` in config/lead_appointments.php.
 */
interface AppointmentOutcomeProvider
{
    /**
     * Re-pulls the lead's appointments, which updates their rows through TrackLeadAppointmentAction:
     * a reschedule or cancel made in the CRM since the last sync, or an outcome a rep already set.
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

    public function markShown(LeadAppointment $appointment): void;

    public function markMissed(LeadAppointment $appointment): void;
}
