<?php

declare(strict_types=1);

namespace App\GraphQL\Scribe\Queries\Purchasing;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Scribe\Purchasing\DataTransferObject\PurchaseOrderPolicy;

class PurchaseOrderPolicyQuery
{
    use ResolvesActingContext;

    public function current(): array
    {
        return PurchaseOrderPolicy::forCompany($this->actingContext()->company)->toArray();
    }
}
