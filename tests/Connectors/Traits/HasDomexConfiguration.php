<?php

declare(strict_types=1);

namespace Tests\Connectors\Traits;

use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Domex\Enums\ConfigurationEnum;

trait HasDomexConfiguration
{
    public const string DOMEX_TOKEN_URL = 'https://login.iplus.tech/oauth2/token';
    public const string DOMEX_API_HOST = 'https://api.iplus.tech/v2';
    public const string DOMEX_USERNAME = 'D01-TEST';

    protected function configureDomex(Companies $company, ?string $clientId = null): void
    {
        $company->set(ConfigurationEnum::TOKEN_URL->value, self::DOMEX_TOKEN_URL);
        $company->set(ConfigurationEnum::BASE_URL->value, self::DOMEX_API_HOST);
        $company->set(ConfigurationEnum::CLIENT_ID->value, $clientId ?? 'client-' . uniqid());
        $company->setEncrypted(ConfigurationEnum::CLIENT_SECRET->value, 'secret-' . uniqid());
        $company->set(ConfigurationEnum::USERNAME->value, self::DOMEX_USERNAME);
        $company->setEncrypted(ConfigurationEnum::PASSWORD->value, 'password-' . uniqid());
    }
}
