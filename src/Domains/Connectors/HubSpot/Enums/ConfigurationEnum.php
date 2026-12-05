<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Enums;

use Kanvas\Companies\Models\Companies;

/**
 * Company settings a connection keeps. Tokens are stored encrypted.
 */
enum ConfigurationEnum: string
{
    case ACCESS_TOKEN = 'hubspot_access_token';
    case REFRESH_TOKEN = 'hubspot_refresh_token';
    case TOKEN_EXPIRES_AT = 'hubspot_access_token_expires_at';
    case SCOPES = 'hubspot_scopes';

    /**
     * HubSpot owner id => Kanvas user id, for the owners whose email is a user of the company.
     */
    case OWNERS = 'hubspot_owners';

    /**
     * The lead statuses a deal's stage maps to: `open`, `won`, `lost` => lead status id.
     */
    case STATUS_MAP = 'hubspot_status_map';

    /**
     * App setting: the frontend screen the browser returns to after consent.
     */
    case OAUTH_RETURN_URL = 'hubspot_oauth_return_url';

    /**
     * Everything a connection writes on the company, which a disconnect removes.
     *
     * @return list<string>
     */
    public static function companyKeys(): array
    {
        return [
            self::ACCESS_TOKEN->value,
            self::REFRESH_TOKEN->value,
            self::TOKEN_EXPIRES_AT->value,
            self::SCOPES->value,
            self::OWNERS->value,
            self::STATUS_MAP->value,
        ];
    }

    /**
     * A map the connection keeps on the company (OWNERS, STATUS_MAP), with its ids as ints.
     *
     * @return array<string, int>
     */
    public function idMap(Companies $company): array
    {
        $map = $company->get($this->value);

        return is_array($map) ? array_map('intval', $map) : [];
    }
}
