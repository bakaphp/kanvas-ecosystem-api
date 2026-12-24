<?php

declare(strict_types=1);

namespace Kanvas\Auth\Socialite\Decoders;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use Kanvas\Auth\Exceptions\AuthenticationException;
use Throwable;

/**
 * Reads a Sign In with Apple identity token, checked against Apple's public keys.
 */
class ASDecoder
{
    public const string ISSUER = 'https://appleid.apple.com';
    private const string KEYS_URL = 'https://appleid.apple.com/auth/keys';

    /**
     * @return array<string, mixed>
     */
    public static function decodeIdentityToken(string $identityToken): array
    {
        $keys = Http::timeout(10)->get(self::KEYS_URL)->throw()->json();

        try {
            $claims = (array) JWT::decode($identityToken, JWK::parseKeySet($keys, 'RS256'));
        } catch (Throwable) {
            throw new AuthenticationException('Invalid token for apple login user');
        }

        if (($claims['iss'] ?? null) !== self::ISSUER) {
            throw new AuthenticationException('Invalid token for apple login user');
        }

        return $claims;
    }
}
