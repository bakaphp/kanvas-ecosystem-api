<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Support;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;

/**
 * A connected company, resolved once for a sync: its row, app, company, client, and the user records
 * created from HubSpot are attributed to (whoever connected HubSpot, else the company's owner).
 */
final readonly class HubSpotConnection
{
    public function __construct(
        public IntegrationsCompany $integrationCompany,
        public Apps $app,
        public Companies $company,
        public HubSpotClient $client,
        public Users $user,
    ) {
    }

    public static function of(IntegrationsCompany $integrationCompany): self
    {
        $client = HubSpotClient::for($integrationCompany);
        $company = $client->company;

        return new self(
            integrationCompany: $integrationCompany,
            app: Apps::getById((int) $integrationCompany->apps_id),
            company: $company,
            client: $client,
            user: $integrationCompany->getOAuthReceiver()?->user ?? $company->user,
        );
    }

    public function hubId(): int
    {
        return $this->client->hubId;
    }

    public function links(): HubSpotLink
    {
        return $this->client->links();
    }
}
