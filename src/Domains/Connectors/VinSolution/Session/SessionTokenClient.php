<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Session;

use GuzzleHttp\Client as GuzzleClient;

/**
 * Base for the CarDashboard APIs that take the token SessionTokenService mints. Not the PublicAPI
 * Client, which runs on the client_credentials token.
 */
abstract class SessionTokenClient
{
    public function __construct(
        protected GuzzleClient $client = new GuzzleClient(['timeout' => 30, 'connect_timeout' => 10]),
    ) {
    }

    /**
     * @return array<string, string>
     */
    protected function headers(string $accessToken, string $accept = 'application/json'): array
    {
        return [
            'Authorization' => 'Bearer ' . $accessToken,
            'Accept' => $accept,
        ];
    }
}
