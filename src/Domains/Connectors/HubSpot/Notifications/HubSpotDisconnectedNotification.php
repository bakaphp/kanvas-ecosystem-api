<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Notifications;

use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\AgentRuntime\Notifications\AbstractTemplatedNotification;

/**
 * Sent once when HubSpot stops honouring a company's connection (the app was uninstalled or its access
 * revoked), to whoever connected it. Only connecting again fixes it, and nothing syncs until then.
 */
class HubSpotDisconnectedNotification extends AbstractTemplatedNotification
{
    public const string TEMPLATE_NAME = 'hubspot_disconnected';

    public function __construct(Companies $company)
    {
        parent::__construct($company, [
            'company' => $company,
        ]);

        $this->setSubject(sprintf('HubSpot disconnected from %s', $company->name));
        $this->setData([
            'company_name' => $company->name,
        ]);
    }
}
