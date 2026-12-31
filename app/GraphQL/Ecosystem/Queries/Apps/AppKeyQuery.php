<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Queries\Apps;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Apps\Models\AppKey;

class AppKeyQuery
{
    use ResolvesActingContext;

    public function secret(AppKey $appKey): string
    {
        $this->refuseAccessToken();

        return $appKey->client_secret_id;
    }
}
