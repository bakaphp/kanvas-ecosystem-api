<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Granola\Services;

use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Kanvas\Connectors\Granola\Enums\ConfigurationEnum;

class GranolaService
{
    public const string API_URL = 'https://public-api.granola.ai';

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
     * Granola generates the signing secret and returns it in this response only.
     *
     * @param list<string> $events
     *
     * @return array{id: string, signing_secret: string}
     */
    public function createWebhookEndpoint(string $url, array $events): array
    {
        $endpoint = (array) $this->request()
            ->post('/v1/webhook-endpoints', [
                'url' => $url,
                'scopes' => ['workspace'],
                'events' => $events,
            ])
            ->throw()
            ->json();

        return [
            'id' => (string) ($endpoint['id'] ?? ''),
            'signing_secret' => (string) ($endpoint['signing_secret'] ?? ''),
        ];
    }

    public function deleteWebhookEndpoint(string $endpointId): void
    {
        $response = $this->request()->delete('/v1/webhook-endpoints/' . rawurlencode($endpointId));

        if (! $response->notFound()) {
            $response->throw();
        }
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl(self::API_URL)
            ->withToken($this->apiKey)
            ->acceptJson()
            ->timeout(self::TIMEOUT_SECONDS);
    }
}
