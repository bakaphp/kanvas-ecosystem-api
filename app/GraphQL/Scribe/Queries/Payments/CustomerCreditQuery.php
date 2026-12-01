<?php

declare(strict_types=1);

namespace App\GraphQL\Scribe\Queries\Payments;

use App\GraphQL\Concerns\ResolvesActingContext;
use Illuminate\Support\Collection;
use Kanvas\Scribe\Payments\Models\Payment;
use Kanvas\Scribe\Payments\Services\CustomerCreditService;

class CustomerCreditQuery
{
    use ResolvesActingContext;

    /**
     * @return Collection<int, Payment>
     */
    public function available(mixed $rootValue, array $request): Collection
    {
        $ctx = $this->actingContext();

        return new CustomerCreditService()->forCustomer(
            $ctx->app,
            $ctx->company,
            (int) $request['customer_organization_id']
        );
    }
}
