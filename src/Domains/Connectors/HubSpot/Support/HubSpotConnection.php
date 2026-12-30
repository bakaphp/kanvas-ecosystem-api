<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Support;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;

/**
 * A connected company, resolved once for a sync: its row, app, company, client, and the user records
 * created from HubSpot are attributed to (whoever connected HubSpot, else the company's owner).
 */
final readonly class HubSpotConnection
{
    public const string COMPANIES_SCOPE = 'crm.objects.companies.read';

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
            app: $client->app,
            company: $company,
            client: $client,
            user: $integrationCompany->getOAuthReceiver()?->user ?? $company->user,
        );
    }

    public function hubId(): int
    {
        return $this->client->hubId;
    }

    /**
     * Whether the account granted the optional companies scope. An account that installed before it
     * existed keeps syncing contacts and deals without organizations until it approves again. When the
     * granted scopes were never recorded, companies are tried and a 403 skips them.
     */
    public function readsCompanies(): bool
    {
        $granted = trim((string) $this->company->get(ConfigurationEnum::SCOPES->value));

        return $granted === '' || in_array(self::COMPANIES_SCOPE, explode(' ', $granted), true);
    }

    public function links(): HubSpotLink
    {
        return $this->client->links();
    }
}
