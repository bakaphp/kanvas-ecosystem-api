<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Domex;

use Baka\Contracts\CompanyInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Kanvas\Connectors\Domex\Enums\ConfigurationEnum;
use Kanvas\Exceptions\ValidationException;

class Client
{
    public const string TOKEN_CACHE_PREFIX = 'domex-token:';
    public const int TOKEN_EXPIRY_MARGIN_SECONDS = 60;

    public function __construct(protected CompanyInterface $company)
    {
    }

    public function get(string $path, array $query = []): array
    {
        return (array) $this->request()->get($path, $query)->throw()->json();
    }

    public function post(string $path, array $payload): array
    {
        return (array) $this->request()->post($path, $payload)->throw()->json();
    }

    public function put(string $path, array $payload): array
    {
        return (array) $this->request()->put($path, $payload)->throw()->json();
    }

    public function accessToken(): string
    {
        $form = array_filter([
            'grant_type' => 'password',
            'client_id' => $this->setting(ConfigurationEnum::CLIENT_ID),
            'client_secret' => $this->setting(ConfigurationEnum::CLIENT_SECRET),
            'username' => $this->setting(ConfigurationEnum::USERNAME),
            'password' => $this->setting(ConfigurationEnum::PASSWORD),
            'scope' => ConfigurationEnum::SCOPE->valueFor($this->company),
        ], fn (string $value): bool => $value !== '');
        $tokenUrl = ConfigurationEnum::TOKEN_URL->valueFor($this->company);

        $cacheKey = self::TOKEN_CACHE_PREFIX . hash('sha256', $tokenUrl . '|' . implode('|', $form));
        $cached = Cache::get($cacheKey);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response = Http::asForm()
            ->acceptJson()
            ->timeout(15)
            ->post($tokenUrl, $form)
            ->throw();

        $token = (string) $response->json('access_token');

        if ($token === '') {
            throw new ValidationException('Domex did not return an access token');
        }

        $ttl = (int) $response->json('expires_in', 0) - self::TOKEN_EXPIRY_MARGIN_SECONDS;

        if ($ttl > 0) {
            Cache::put($cacheKey, $token, $ttl);
        }

        return $token;
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl(ConfigurationEnum::BASE_URL->valueFor($this->company))
            ->withToken($this->accessToken())
            ->acceptJson()
            ->asJson()
            ->timeout(30);
    }

    private function setting(ConfigurationEnum $key): string
    {
        $value = $this->company->get($key->value);

        if (empty($value)) {
            throw new ValidationException("Domex setting {$key->value} is missing");
        }

        return (string) $value;
    }
}
