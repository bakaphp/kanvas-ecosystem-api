<?php

declare(strict_types=1);

namespace Kanvas\Auth;

use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Sessions\Models\Sessions;
use Lcobucci\JWT\Exception as JwtException;
use Lcobucci\JWT\Token\Plain;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\SignedWith;

/**
 * A short-lived stand-in for a user's app key, sent in the same header. It lives no longer than the
 * session that asked for it or the key it stands for, whichever ends first.
 */
final readonly class AppAccessToken
{
    /**
     * Not the login token's issuer, so neither one is accepted in the other's place.
     */
    private const string ISSUER = 'kanvas-app-access';

    private const string SESSION_CLAIM = 'accessSession';

    private function __construct(
        public string $token,
        public AppKey $appKey,
        public int $expiresIn,
    ) {
    }

    public static function issue(AppKey $appKey, Sessions $session): self
    {
        $config = Jwt::getConfig();
        $now = new DateTimeImmutable();
        $expiresIn = min(array_filter([
            $now->getTimestamp() + (int) config('kanvas.app_key.access_token_seconds'),
            $session->expires_at->getTimestamp(),
            $appKey->expires_at ? Carbon::parse($appKey->expires_at)->getTimestamp() : null,
        ])) - $now->getTimestamp();

        $token = $config->builder()
            ->issuedBy(self::ISSUER)
            ->permittedFor($appKey->app->key)
            ->relatedTo($appKey->client_id)
            ->issuedAt($now)
            ->expiresAt($now->modify("+{$expiresIn} seconds"))
            ->withClaim(self::SESSION_CLAIM, $session->id)
            ->getToken($config->signer(), $config->signingKey());

        return new self($token->toString(), $appKey, $expiresIn);
    }

    /**
     * App key secrets are alphanumeric, so the dots of a JWT tell the two apart.
     */
    public static function isAccessToken(string $value): bool
    {
        return substr_count($value, '.') === 2;
    }

    public static function resolve(string $value): ?self
    {
        $config = Jwt::getConfig();
        $now = new DateTimeImmutable();

        try {
            $token = $config->parser()->parse($value);
        } catch (JwtException) {
            return null;
        }

        $isOurs = $config->validator()->validate(
            $token,
            new IssuedBy(self::ISSUER),
            new SignedWith($config->signer(), $config->verificationKey())
        );

        if (! $isOurs || ! $token instanceof Plain || $token->isExpired($now)) {
            return null;
        }

        $appKey = AppKey::notDeleted()->where('client_id', $token->claims()->get('sub'))->first();

        if ($appKey === null || $appKey->hasExpired()) {
            return null;
        }

        $signedIn = Sessions::query()
            ->where('id', $token->claims()->get(self::SESSION_CLAIM))
            ->where('users_id', $appKey->users_id)
            ->exists();

        return $signedIn
            ? new self($value, $appKey, $token->claims()->get('exp')->getTimestamp() - $now->getTimestamp())
            : null;
    }
}
