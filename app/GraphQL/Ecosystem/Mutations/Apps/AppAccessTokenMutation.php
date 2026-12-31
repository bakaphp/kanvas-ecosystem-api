<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Mutations\Apps;

use App\GraphQL\Concerns\ResolvesOwnAppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\AppAccessToken;
use Kanvas\Sessions\Models\Sessions;

class AppAccessTokenMutation
{
    use ResolvesOwnAppKey;

    public function create(mixed $root, array $request): array
    {
        $accessToken = AppAccessToken::issue(
            $this->ownAppKey((string) $request['app']),
            Sessions::getById(auth()->getRequestJwtToken()->claims()->get('sessionId'), app(Apps::class))
        );

        return [
            'token' => $accessToken->token,
            'expires_in' => $accessToken->expiresIn,
        ];
    }
}
