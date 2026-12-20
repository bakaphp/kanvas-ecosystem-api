<?php

declare(strict_types=1);

use Kanvas\Connectors\VinSolution\Appointments\VinSolutionAppointmentOutcomeProvider;

return [
    /*
     * AppointmentOutcomeProvider per `lead_appointments.provider`. A provider missing here leaves its
     * rows pending: reconciliation skips them rather than calling them missed.
     */
    'providers' => [
        VinSolutionAppointmentOutcomeProvider::KEY => VinSolutionAppointmentOutcomeProvider::class,
    ],
];
