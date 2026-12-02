<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot;

use Illuminate\Support\Facades\Http;
use Kanvas\Connectors\HubSpot\Contracts\HubSpotApiInterface;
use Kanvas\Exceptions\ValidationException;

final class Client implements HubSpotApiInterface
{
    private const string BASE_URL = 'https://api.hubapi.com';

    public function __construct(private readonly string $accessToken)
    {
        if ($this->accessToken === '') {
            throw new ValidationException('HubSpot access token is not configured');
        }
    }

    public function request(string $method, string $path, array $data = []): array
    {
        $request = Http::withToken($this->accessToken)
            ->acceptJson()
            ->timeout(30);

        $response = match (strtolower($method)) {
            'get' => $request->get(self::BASE_URL . $path, $data),
            'post' => $request->post(self::BASE_URL . $path, $data),
            'patch' => $request->patch(self::BASE_URL . $path, $data),
            'put' => $request->put(self::BASE_URL . $path, $data),
            'delete' => $request->delete(self::BASE_URL . $path),
            default => throw new ValidationException('Unsupported HubSpot API method'),
        };

        if ($response->failed()) {
            throw new ValidationException(
                'HubSpot API error (HTTP ' . $response->status() . '): ' . $response->body()
            );
        }

        $decoded = $response->json();

        return is_array($decoded) ? $decoded : [];
    }
}
