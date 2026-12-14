<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\DataTransferObject;

final readonly class HubSpotTokens
{
    /**
     * @param list<string> $scopes
     */
    public function __construct(
        public string $accessToken,
        public ?string $refreshToken,
        public int $expiresIn,
        public ?int $hubId,
        public array $scopes,
    ) {
    }

    /**
     * @param array<string, mixed> $response
     */
    public static function fromResponse(array $response): self
    {
        $refreshToken = $response['refresh_token'] ?? null;
        $hubId = $response['hub_id'] ?? null;
        $scopes = $response['scopes'] ?? [];

        return new self(
            accessToken: (string) ($response['access_token'] ?? ''),
            refreshToken: is_string($refreshToken) && $refreshToken !== '' ? $refreshToken : null,
            expiresIn: (int) ($response['expires_in'] ?? 0),
            hubId: is_numeric($hubId) ? (int) $hubId : null,
            scopes: is_array($scopes) ? array_values(array_map('strval', $scopes)) : [],
        );
    }
}
