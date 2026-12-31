<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Queries;

use App\GraphQL\Concerns\ResolvesActingContext;
use Illuminate\Support\Carbon;
use Kanvas\Souk\Orders\Enums\DateGroupByEnum;
use Kanvas\Souk\Shipping\Details\Actions\GetCarrierPayablesAction;
use Kanvas\Souk\Shipping\Details\Actions\GetPendingCarrierShipmentsAction;

class CarrierPayablesQuery
{
    use ResolvesActingContext;

    public function payables(mixed $root, array $request): array
    {
        $ctx = $this->actingContext();

        return new GetCarrierPayablesAction(
            app: $ctx->app,
            company: $ctx->company,
            groupBy: DateGroupByEnum::from(strtolower($request['groupBy'] ?? DateGroupByEnum::MONTH->value)),
            from: isset($request['from']) ? Carbon::parse($request['from']) : null,
            to: isset($request['to']) ? Carbon::parse($request['to']) : null,
        )->execute();
    }

    public function pending(mixed $root, array $request): array
    {
        $ctx = $this->actingContext();

        return new GetPendingCarrierShipmentsAction($ctx->app, $ctx->company)->execute();
    }
}
