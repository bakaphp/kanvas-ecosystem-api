<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Queries\Apps;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Apps\Models\AppKey;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;

class AppKeyQuery
{
    use ResolvesActingContext;

    public function secret(AppKey $appKey): string
    {
        if ($this->actingThroughAccessToken()) {
            throw new AuthorizationException('Not available with an access token.');
        }

        return $appKey->client_secret_id;
    }
}
