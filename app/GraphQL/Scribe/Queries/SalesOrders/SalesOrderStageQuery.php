<?php

declare(strict_types=1);

namespace App\GraphQL\Scribe\Queries\SalesOrders;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Scribe\SalesOrders\Services\SalesOrderStageSummaryService;

class SalesOrderStageQuery
{
    use ResolvesActingContext;

    public function summary(mixed $rootValue, array $request): array
    {
        $ctx = $this->actingContext();

        return new SalesOrderStageSummaryService()->summarize(
            $ctx->app,
            $ctx->company,
            (bool) ($request['intake_only'] ?? false)
        );
    }
}
