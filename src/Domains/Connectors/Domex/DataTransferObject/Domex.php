<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Domex\DataTransferObject;

use Baka\Support\Str;
use Kanvas\Connectors\Domex\Enums\ConfigurationEnum;
use Kanvas\Exceptions\ValidationException;

class Domex
{
    private const array REQUIRED_FIELDS = ['client_id', 'client_secret', 'username', 'password'];

    private const string ALLOWED_HOST = 'iplus.tech';

    public function __construct(
        public readonly string $clientId,
        public readonly string $clientSecret,
        public readonly string $username,
        public readonly string $password,
        public readonly string $tokenUrl = ConfigurationEnum::DEFAULT_TOKEN_URL,
        public readonly string $baseUrl = ConfigurationEnum::DEFAULT_BASE_URL,
        public readonly ?string $scope = null,
        public readonly array $services = [],
    ) {
    }

    public static function viaRequest(array $data): self
    {
        foreach (self::REQUIRED_FIELDS as $field) {
            if (Str::trimToNull($data[$field] ?? null) === null) {
                throw new ValidationException("Domex {$field} is required");
            }
        }

        return new self(
            clientId: trim((string) $data['client_id']),
            clientSecret: (string) $data['client_secret'],
            username: trim((string) $data['username']),
            password: (string) $data['password'],
            tokenUrl: self::iplusUrl($data['token_url'] ?? null, ConfigurationEnum::DEFAULT_TOKEN_URL),
            baseUrl: rtrim(self::iplusUrl($data['base_url'] ?? null, ConfigurationEnum::DEFAULT_BASE_URL), '/'),
            scope: Str::trimToNull($data['scope'] ?? null),
            services: self::parseServices($data['services'] ?? null),
        );
    }

    private static function iplusUrl(mixed $value, string $default): string
    {
        $url = Str::trimToNull($value) ?? $default;
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $isIplus = $host === self::ALLOWED_HOST || str_ends_with($host, '.' . self::ALLOWED_HOST);

        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || ! $isIplus) {
            throw new ValidationException('Domex URLs must be https on ' . self::ALLOWED_HOST);
        }

        return $url;
    }

    private static function parseServices(mixed $value): array
    {
        $services = [];

        foreach (explode(',', (string) $value) as $entry) {
            [$code, $name] = array_pad(explode(':', $entry, 2), 2, null);
            $code = Str::trimToNull($code);

            if ($code === null) {
                continue;
            }

            $services[] = ['code' => $code, 'name' => Str::trimToNull($name) ?? $code];
        }

        return $services;
    }
}
