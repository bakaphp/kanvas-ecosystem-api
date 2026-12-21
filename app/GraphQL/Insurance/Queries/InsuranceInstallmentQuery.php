<?php

declare(strict_types=1);

namespace App\GraphQL\Insurance\Queries;

use App\GraphQL\Concerns\ResolvesActingContext;
use Illuminate\Support\Collection;
use Kanvas\Insurance\Services\InsuranceInstallmentAccess;

class InsuranceInstallmentQuery
{
    use ResolvesActingContext;

    public function list(mixed $rootValue, array $request): Collection
    {
        $ctx = $this->actingContext();
        $order = InsuranceInstallmentAccess::ownedOrder((int) $request['order_id'], $ctx->user, $ctx->app);

        return InsuranceInstallmentAccess::forOrder($order);
    }
}
