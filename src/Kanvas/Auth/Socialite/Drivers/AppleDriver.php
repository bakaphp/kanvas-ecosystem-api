<?php

declare(strict_types=1);

namespace Kanvas\Auth\Socialite\Drivers;

use Baka\Support\Random;
use Illuminate\Support\Facades\Log;
use Kanvas\Auth\Exceptions\AuthenticationException;
use Kanvas\Auth\Socialite\Contracts\DriverInterface;
use Kanvas\Auth\Socialite\DataTransferObject\User;
use Kanvas\Auth\Socialite\Decoders\ASDecoder;
use Override;

/**
 * @todo delegate the implementation of to a package
 */
class AppleDriver implements DriverInterface
{
    public function __construct(protected array $config)
    {
    }

    #[Override]
    public function getUserFromToken(string $token): User
    {
        $data = ASDecoder::decodeIdentityToken($token);
        $this->assertIssuedForThisApp($data['aud'] ?? null);

        if (empty($data['email']) || ! filter_var($data['email_verified'] ?? true, FILTER_VALIDATE_BOOL)) {
            throw new AuthenticationException('Apple did not share a verified email for this account');
        }

        $displayname = Random::generateDisplayName($data['email']);

        return User::from([
            'id' => $data['sub'],
            'email' => $data['email'],
            'nickname' => $displayname,
            'name' => $displayname,
            'token' => $token,
        ]);
    }

    /**
     * `client_id` holds every audience the app signs in with: the bundle id on iOS, the services id on web.
     */
    private function assertIssuedForThisApp(mixed $audience): void
    {
        $clientIds = array_filter((array) ($this->config['client_id'] ?? []));

        if ($clientIds === []) {
            Log::warning('auth.apple_client_id_missing', ['audience' => $audience]);

            return;
        }

        if (! in_array($audience, $clientIds, true)) {
            throw new AuthenticationException('Invalid token for apple login user');
        }
    }
}
