<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Queries\Apps;

use Kanvas\Apps\Models\AppKey;
use Kanvas\Auth\AppAccessToken;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;

class AppKeyQuery
{
    public function secret(AppKey $appKey): string
    {
        if (app()->bound(AppAccessToken::class)) {
            throw new AuthorizationException('Not available with an access token.');
        }

        return $appKey->client_secret_id;
    }
}
