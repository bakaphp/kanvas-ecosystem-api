<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\SingleActiveLead\Contracts;

use Kanvas\Guild\Leads\Models\Lead;

/**
 * A CRM that owns a lead's status. When a person has two open leads, the CRM decides which one
 * stays open, so Kanvas asks it again instead of holding or promoting a lead itself. Implemented by
 * the connector and listed in config/guild.php.
 */
interface LeadStatusSource
{
    public function manages(Lead $lead): bool;

    /**
     * Pulls the lead's current status from the CRM and saves it on the lead.
     */
    public function refresh(Lead $lead): void;
}
