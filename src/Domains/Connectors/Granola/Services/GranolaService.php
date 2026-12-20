<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Granola\Services;

use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Kanvas\Connectors\Granola\Enums\ConfigurationEnum;

class GranolaService
{
    public const string API_URL = 'https://public-api.granola.ai';

    private const array WORKSPACE_SCOPES = ['workspace'];

    private const array PERSONAL_SCOPES = ['personal', 'public'];

    private const int TIMEOUT_SECONDS = 20;

    public function __construct(
        private readonly string $apiKey,
    ) {
    }

    public static function forCompany(CompanyInterface $company): ?self
    {
        $apiKey = Str::trimToNull((string) $company->get(ConfigurationEnum::API_KEY->value));

        return $apiKey === null ? null : new self($apiKey);
    }

    /**
     * Null when Granola answers 404: the note is gone, the key cannot read it, or it has no summary yet.
     * A transcript too large to inline (413) falls back to the note without it, whose summary still routes.
     *
     * @return array<string, mixed>|null
     */
    public function note(string $noteId): ?array
    {
        $path = '/v1/notes/' . rawurlencode($noteId);
        $response = $this->request()->get($path, ['include' => 'transcript']);

        if ($response->status() === 413) {
            $response = $this->request()->get($path);
        }

        if ($response->notFound()) {
            return null;
        }

        return (array) $response->throw()->json();
    }

    /**
     * Granola generates the signing secret and returns it in this response only. Only a workspace key may
     * use the `workspace` scope and nothing in the key says which kind it is, so a refused scope is how a
     * personal key is recognised: it registers again with the personal scopes.
     *
     * @param list<string> $events
     *
     * @return array{id: string, signing_secret: string, scopes: list<string>}
     */
    public function createWebhookEndpoint(string $url, array $events): array
    {
        $scopes = self::WORKSPACE_SCOPES;
        $response = $this->postWebhookEndpoint($url, $events, $scopes);

        if ($response->status() === 400 && str_contains(strtolower($response->body()), 'scope')) {
            $scopes = self::PERSONAL_SCOPES;
            $response = $this->postWebhookEndpoint($url, $events, $scopes);
        }

        $endpoint = (array) $response->throw()->json();

        return [
            'id' => (string) ($endpoint['id'] ?? ''),
            'signing_secret' => (string) ($endpoint['signing_secret'] ?? ''),
            'scopes' => $scopes,
        ];
    }

    public function deleteWebhookEndpoint(string $endpointId): void
    {
        $response = $this->request()->delete('/v1/webhook-endpoints/' . rawurlencode($endpointId));

        if (! $response->notFound()) {
            $response->throw();
        }
    }

    /**
     * @param list<string> $events
     * @param list<string> $scopes
     */
    private function postWebhookEndpoint(string $url, array $events, array $scopes): Response
    {
        return $this->request()->post('/v1/webhook-endpoints', [
            'url' => $url,
            'scopes' => $scopes,
            'events' => $events,
        ]);
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl(self::API_URL)
            ->withToken($this->apiKey)
            ->acceptJson()
            ->timeout(self::TIMEOUT_SECONDS);
    }
}
