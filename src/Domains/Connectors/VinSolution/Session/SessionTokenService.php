<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Session;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use GuzzleHttp\Exception\ClientException;
use Illuminate\Support\Facades\Redis;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Exceptions\ValidationException;

/**
 * Mints the CarDashboard token from the company's stored session cookies. A token lives only as long as
 * the session has left (15 min seen), so it is cached for its own `expiresIn`, under a key carrying the
 * cookies' fingerprint: storing a new session is what replaces the token.
 */
class SessionTokenService
{
    private const int EXPIRY_MARGIN_SECONDS = 120;
    private const int UNAUTHORIZED = 401;

    public function __construct(
        protected AppInterface $app,
        protected CompanyInterface $company,
        protected SessionClient $client = new SessionClient(),
    ) {
    }

    public static function isStored(CompanyInterface $company): bool
    {
        return Str::trimToNull((string) $company->get(ConfigurationEnum::SESSION_COOKIES->value)) !== null;
    }

    public function getAccessToken(): string
    {
        $cookies = $this->cookies();

        if (($cached = Redis::get($this->cacheKey($cookies))) !== null) {
            return $cached;
        }

        return $this->mint($cookies);
    }

    /**
     * Runs a CarDashboard call with the token, and once more on a fresh one when VinSolutions refuses
     * it (a session signed out before its token expired). A refused call did nothing, so the retry
     * cannot double it.
     *
     * @template T
     * @param callable(string): T $call
     * @return T
     */
    public function withAccessToken(callable $call): mixed
    {
        try {
            return $call($this->getAccessToken());
        } catch (ClientException $e) {
            if ($e->getResponse()->getStatusCode() !== self::UNAUTHORIZED) {
                throw $e;
            }
        }

        $cookies = $this->cookies();
        Redis::del($this->cacheKey($cookies));

        return $call($this->mint($cookies));
    }

    /**
     * The stored session itself, for the CarDashboard calls that are signed by it instead of the token.
     */
    public function cookies(): string
    {
        $cookies = (string) $this->company->get(ConfigurationEnum::SESSION_COOKIES->value);

        if ($cookies === '') {
            throw new ValidationException('No VinSolutions session cookies stored for this company');
        }

        return $cookies;
    }

    private function cacheKey(string $cookies): string
    {
        return sprintf(
            'vinSolutionSessionToken-%d-%d-%s',
            $this->app->getId(),
            $this->company->getId(),
            substr(sha1($cookies), 0, 16)
        );
    }

    private function mint(string $cookies): string
    {
        $token = $this->client->getToken($cookies);
        $ttl = (int) floor((float) ($token['expiresIn'] ?? 0)) - self::EXPIRY_MARGIN_SECONDS;

        if ($ttl > 0) {
            Redis::set($this->cacheKey($cookies), $token['accessToken'], 'EX', $ttl);
        }

        return $token['accessToken'];
    }
}
