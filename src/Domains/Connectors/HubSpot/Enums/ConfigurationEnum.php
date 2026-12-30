<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Enums;

use Kanvas\Companies\Models\Companies;
use LogicException;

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
     * User setting `hubspot_owner_id_{company id}`: the HubSpot owner a user is pinned to when their
     * email differs between the two systems, which OWNERS can't match. Wins over OWNERS.
     */
    case OWNER_PIN = 'hubspot_owner_id';

    /**
     * The lead statuses a deal's stage maps to: `open`, `won`, `lost` => lead status id.
     */
    case STATUS_MAP = 'hubspot_status_map';

    /**
     * App setting: the frontend screen the browser returns to after consent.
     */
    case OAUTH_RETURN_URL = 'hubspot_oauth_return_url';

    /**
     * App settings for an app with its own HubSpot app; unset, the server's `services.hubspot` is used
     * (HubSpotCredentials).
     */
    case APP_ID = 'hubspot_app_id';
    case CLIENT_ID = 'hubspot_client_id';
    case CLIENT_SECRET = 'hubspot_client_secret';
    case APP_SCOPES = 'hubspot_app_scopes';
    case APP_OPTIONAL_SCOPES = 'hubspot_app_optional_scopes';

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
     * The key under the server's `services.hubspot` an app setting falls back to.
     */
    public function serverKey(): string
    {
        return match ($this) {
            self::APP_ID => 'app_id',
            self::CLIENT_ID => 'client_id',
            self::CLIENT_SECRET => 'client_secret',
            self::APP_SCOPES => 'scopes',
            self::APP_OPTIONAL_SCOPES => 'optional_scopes',
            default => throw new LogicException($this->value . ' has no server default.'),
        };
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
