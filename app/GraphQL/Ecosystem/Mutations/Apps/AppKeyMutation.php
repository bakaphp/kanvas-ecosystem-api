<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Mutations\Apps;

use App\GraphQL\Concerns\ConfirmsPassword;
use App\GraphQL\Concerns\ResolvesOwnAppKey;
use Kanvas\Apps\Actions\RotateAppKeyAction;

class AppKeyMutation
{
    use ConfirmsPassword;
    use ResolvesOwnAppKey;

    public function rotate(mixed $root, array $request): array
    {
        $appKey = $this->ownAppKey((string) $request['app']);
        $this->confirmPassword((string) $request['password']);

        return ['secret' => new RotateAppKeyAction($appKey)->execute()->client_secret_id];
    }
}
