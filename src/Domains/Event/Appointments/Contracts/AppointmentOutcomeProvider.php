<?php

declare(strict_types=1);

namespace Kanvas\Event\Appointments\Contracts;

use Baka\Contracts\AppInterface;
use Carbon\CarbonInterface;
use Kanvas\Companies\Models\Companies;
use Kanvas\Event\Appointments\DataTransferObject\ShowroomVisit;
use Kanvas\Event\Appointments\Exceptions\AppointmentOutcomeUnavailableException;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * What reconciliation needs from the system that knows who came in: a CRM, here. The connector
 * implements it and hands it to ReconcileAppointmentsAction from its own job. Its ids never reach the
 * Event domain: how an Event maps to an appointment over there is the connector's own business.
 */
interface AppointmentOutcomeProvider
{
    /**
     * Brings the attendee's appointments up to date on their Events: a reschedule or cancel made in the
     * CRM since the last sync, or an outcome a rep already set. Throws when it could not read them.
     */
    public function refresh(Lead|People $attendee): void;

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
     * The attendee as a visit row would name them, or null when they are not linked to the CRM.
     */
    public function visitorOf(Lead|People $attendee): ?ShowroomVisit;

    /**
     * Both are no-ops for an Event the CRM has no appointment for.
     */
    public function markShown(Event $appointment): void;

    public function markMissed(Event $appointment): void;
}
