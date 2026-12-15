<?php

declare(strict_types=1);

use Kanvas\Connectors\VinSolution\Services\VinSolutionLeadStatusSource;

return [
    /*
     * CRMs that own a lead's status (LeadStatusSource). With Single Active Lead on, a second open
     * lead from one of them is settled by asking the CRM again, never by Kanvas holding or promoting it.
     */
    'lead_status_sources' => [
        VinSolutionLeadStatusSource::class,
    ],
];
