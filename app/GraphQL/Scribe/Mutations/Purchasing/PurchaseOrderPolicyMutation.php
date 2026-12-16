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
        return new ConfigurePurchaseOrderPolicyAction(
            $this->actingContext()->company,
            $request['input']
        )->execute()->toArray();
    }
}
