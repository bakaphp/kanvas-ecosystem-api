<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Domex\Enums;

use Baka\Contracts\CompanyInterface;

enum ConfigurationEnum: string
{
    case BASE_URL = 'domex_base_url';
    case TOKEN_URL = 'domex_token_url';
    case CLIENT_ID = 'domex_client_id';
    case CLIENT_SECRET = 'domex_client_secret';
    case USERNAME = 'domex_username';
    case PASSWORD = 'domex_password';
    case SCOPE = 'domex_scope';
    case SERVICES = 'domex_services';

    public const string DEFAULT_BASE_URL = 'https://api.iplus.tech/v2';
    public const string DEFAULT_TOKEN_URL = 'https://login.iplus.tech/oauth2/token';

    public function default(): ?string
    {
        return match ($this) {
            self::BASE_URL => self::DEFAULT_BASE_URL,
            self::TOKEN_URL => self::DEFAULT_TOKEN_URL,
            default => null,
        };
    }

    public function valueFor(CompanyInterface $company): string
    {
        return (string) ($company->get($this->value) ?: $this->default());
    }

    public static function services(CompanyInterface $company): array
    {
        return array_values(array_filter(
            (array) $company->get(self::SERVICES->value),
            fn (mixed $service): bool => is_array($service) && ! empty($service['code'])
        ));
    }
}
