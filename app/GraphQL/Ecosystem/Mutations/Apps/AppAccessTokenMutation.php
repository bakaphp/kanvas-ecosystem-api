<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Mutations\Apps;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\AppAccessToken;
use Kanvas\Sessions\Models\Sessions;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;

class AppAccessTokenMutation
{
    use ResolvesActingContext;

    public function create(mixed $root, array $request): array
    {
        // A person's own sign-in is what opens an app: neither a key nor another access token does.
        if (empty(request()->bearerToken()) || $this->actingThroughAccessToken()) {
            throw new AuthorizationException('Sign in to open this app.');
        }

        $accessToken = AppAccessToken::issue(
            $this->ownKey((string) $request['app']),
            Sessions::getById(auth()->getRequestJwtToken()->claims()->get('sessionId'), app(Apps::class))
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
        $appKey = $app?->getUserKeys()->first(fn (AppKey $key): bool => ! $key->hasExpired());

        if ($appKey === null) {
            throw new AuthorizationException('You do not have access to this app.');
        }

        return $appKey;
    }
}
