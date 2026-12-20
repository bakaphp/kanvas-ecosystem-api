<?php

declare(strict_types=1);

use Kanvas\Connectors\VinSolution\Appointments\VinSolutionAppointmentOutcomeProvider;

return [
    /*
     * AppointmentOutcomeProviders whose pulls mirror a CRM's appointments as Events on the lead. A CRM
     * not listed here is never reconciled: its appointments are not called missed.
     */
    'providers' => [
        VinSolutionAppointmentOutcomeProvider::KEY => VinSolutionAppointmentOutcomeProvider::class,
    ],
];
