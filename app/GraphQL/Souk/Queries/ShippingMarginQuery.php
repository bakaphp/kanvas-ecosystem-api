<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Queries;

use App\GraphQL\Concerns\ResolvesActingContext;
use Illuminate\Support\Carbon;
use Kanvas\Souk\Shipping\Details\Actions\GetShippingMarginReportAction;

class ShippingMarginQuery
{
    use ResolvesActingContext;

    public function report(mixed $root, array $request): array
    {
        $ctx = $this->actingContext();

        return new GetShippingMarginReportAction(
            app: $ctx->app,
            company: $ctx->company,
            from: isset($request['from']) ? Carbon::parse($request['from'])->startOfDay() : null,
            to: isset($request['to']) ? Carbon::parse($request['to'])->endOfDay() : null,
        )->execute();
    }
}
