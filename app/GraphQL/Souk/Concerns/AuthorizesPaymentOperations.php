<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Concerns;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Apps\Models\Apps;
use Kanvas\Souk\Enums\ConfigurationEnum;
use Kanvas\Users\Models\Users;

trait AuthorizesPaymentOperations
{
    use ResolvesActingContext;

    protected function canOperatePayments(Users $user, Apps $app): bool
    {
        if (! $user->isAdmin()) {
            return false;
        }

        return ! $this->actingThroughAppKeyOnly()
            || ! $app->get(ConfigurationEnum::PAYMENT_OPERATIONS_REQUIRE_USER->value);
    }
}
