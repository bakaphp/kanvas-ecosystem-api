<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Queries\Auth;

use App\GraphQL\Concerns\LimitsPasswordResets;
use App\GraphQL\Concerns\RunsOncePerRequest;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\Services\PasswordResetCode;

class PasswordResetOptionsQuery
{
    use LimitsPasswordResets;
    use RunsOncePerRequest;

    private const int PER_HOUR = 10;
    private const int PER_HOUR_AND_IP = 30;

    /**
     * @return list<array{id: string, channel: string, hint: string}>
     */
    public function options(mixed $rootValue, array $request): array
    {
        $this->assertFirstCallInRequest('passwordResetOptions');

        $app = app(Apps::class);
        $this->limitPasswordReset(
            app: $app,
            action: 'options',
            identifier: $request['identifier'],
            perAccount: self::PER_HOUR,
            perIp: self::PER_HOUR_AND_IP
        );

        return app(PasswordResetCode::class, ['app' => $app])->options($request['identifier']);
    }
}
