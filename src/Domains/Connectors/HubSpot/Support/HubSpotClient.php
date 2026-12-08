<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\HubSpot\Exceptions\HubSpotApiException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Throwable;

/**
 * One company's HubSpot account. Built fresh per use, never cached: under Octane a cached client would
 * keep the token it was built with.
 *
 * Every call passes a per-account throttle under HubSpot's limit (110 per 10 s for a marketplace app)
 * and retries 429 and 5xx, honouring Retry-After.
 */
final class HubSpotClient
{
    private const int REQUESTS_PER_WINDOW = 90;

    private const int WINDOW_SECONDS = 10;

    private const int RETRIES = 3;

    private const int TIMEOUT_SECONDS = 30;

    public function __construct(
        public readonly Companies $company,
        public readonly Apps $app,
        public readonly int $hubId,
    ) {
    }

    public static function for(IntegrationsCompany $integrationCompany): self
    {
        $hubId = HubSpotConnections::hubIdOf($integrationCompany);

        if ($hubId === 0 || ! $integrationCompany->company instanceof Companies) {
            throw new ValidationException('HubSpot is not connected for this company yet.');
        }

        return new self(
            $integrationCompany->company,
            Apps::getById((int) $integrationCompany->apps_id),
            $hubId
        );
    }

    public function links(): HubSpotLink
    {
        return new HubSpotLink($this->hubId, $this->company);
    }

    /**
     * A HubSpot-defined association for a create call's `associations`.
     *
     * @return array<string, mixed>
     */
    public static function association(string $objectId, int $typeId): array
    {
        return [
            'to' => ['id' => $objectId],
            'types' => [['associationCategory' => 'HUBSPOT_DEFINED', 'associationTypeId' => $typeId]],
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = []): array
    {
        return $this->send('GET', $path, ['query' => $query]);
    }

    /**
     * A POST is a create unless the caller says it can safely run twice (a search, an upsert): a
     * create isn't retried after a timeout or a 5xx, since HubSpot may have saved it already and a
     * second one would be a duplicate. A 429 is always retried, as HubSpot refused it before reading it.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function post(string $path, array $body = [], bool $idempotent = false): array
    {
        return $this->send('POST', $path, ['json' => $body], $idempotent);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function patch(string $path, array $body): array
    {
        return $this->send('PATCH', $path, ['json' => $body]);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function put(string $path, array $body = []): array
    {
        return $this->send('PUT', $path, ['json' => $body]);
    }

    public function delete(string $path): void
    {
        $this->send('DELETE', $path, []);
    }

    /**
     * Every page of a list endpoint (`results` + `paging.next.after`).
     *
     * @param array<string, mixed> $query
     * @return list<array<string, mixed>>
     */
    public function all(string $path, array $query = []): array
    {
        $results = [];
        $after = null;

        do {
            $page = $this->get($path, [
                ...$query,
                'limit' => 100,
                ...($after !== null ? ['after' => $after] : []),
            ]);
            array_push($results, ...array_values((array) ($page['results'] ?? [])));
            $after = $page['paging']['next']['after'] ?? null;
        } while ($after !== null);

        return $results;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function send(
        string $method,
        string $path,
        array $options,
        bool $idempotent = true
    ): array {
        $token = new HubSpotTokenStore($this->company, $this->app)->accessToken();

        $response = Redis::throttle('hubspot-api:' . $this->hubId)
            ->allow(self::REQUESTS_PER_WINDOW)
            ->every(self::WINDOW_SECONDS)
            ->block(self::WINDOW_SECONDS * 3)
            ->then(fn (): Response => Http::withToken($token)
                ->acceptJson()
                ->timeout(self::TIMEOUT_SECONDS)
                ->retry(
                    self::RETRIES,
                    fn (int $attempt, Throwable $e): int => $this->retryDelay($attempt, $e),
                    fn (Throwable $e): bool => $this->isRetryable($e, $idempotent),
                    throw: false
                )
                ->send($method, HubSpotOAuth::API_URL . $path, $options));

        if ($response->failed()) {
            $body = $response->json();

            throw new HubSpotApiException(
                $response->status(),
                is_array($body) ? $body : [],
                $method,
                $path
            );
        }

        $body = $response->json();

        return is_array($body) ? $body : [];
    }

    private function isRetryable(Throwable $e, bool $idempotent): bool
    {
        if ($e instanceof RequestException && $e->response->status() === 429) {
            return true;
        }

        if (! $idempotent) {
            return false;
        }

        return $e instanceof ConnectionException
            || ($e instanceof RequestException && $e->response->serverError());
    }

    private function retryDelay(int $attempt, Throwable $e): int
    {
        $retryAfter = $e instanceof RequestException ? (int) $e->response->header('Retry-After') : 0;

        return $retryAfter > 0 ? $retryAfter * 1000 : $attempt * 1000;
    }
}
