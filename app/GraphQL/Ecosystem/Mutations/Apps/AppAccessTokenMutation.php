<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Mutations\Apps;

use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\AppAccessToken;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;

class AppAccessTokenMutation
{
    public function create(mixed $root, array $request): array
    {
        // A person's own sign-in is what opens an app: neither a key nor another access token does.
        if (empty(request()->bearerToken()) || app()->bound(AppAccessToken::class)) {
            throw new AuthorizationException('Sign in to open this app.');
        }

        $accessToken = AppAccessToken::issue(
            $this->ownKey((string) $request['app']),
            (string) auth()->getRequestJwtToken()->claims()->get('sessionId')
        );

        return [
            'token' => $accessToken->token,
            'expires_in' => $accessToken->expiresIn,
        ];
    }

    private function ownKey(string $appUuid): AppKey
    {
        /** @var Apps|null $app */
        $app = Apps::query()->userAssociated()->where('apps.key', $appUuid)->first();
        $appKey = $app?->getUserKeys()->first();

        if ($appKey === null || $appKey->hasExpired()) {
            throw new AuthorizationException('You do not have access to this app.');
        }

        return $appKey;
    }
}
