<?php

declare(strict_types=1);

namespace App\GraphQL\Scribe\Mutations\Purchasing;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Scribe\Purchasing\Actions\ConfigurePurchaseOrderPolicyAction;

class PurchaseOrderPolicyMutation
{
    use ResolvesActingContext;

    public function configure(mixed $rootValue, array $request): array
    {
        $ctx = $this->actingContext();

        return new ConfigurePurchaseOrderPolicyAction(
            $ctx->company,
            $request['input'],
            $ctx->user
        )->execute()->toArray();
    }
}
