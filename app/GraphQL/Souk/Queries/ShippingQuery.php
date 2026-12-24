<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Queries;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Enums\AppEnums;
use Kanvas\Souk\Shipping\Actions\GetCartShippingQuotesAction;
use Kanvas\Souk\Shipping\Actions\ListShippingServicesAction;
use Kanvas\Souk\Shipping\Actions\ResolveShippingContextAction;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingQuote;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingService;

class ShippingQuery
{
    use ResolvesActingContext;

    public function services(mixed $root, array $request): array
    {
        $ctx = $this->actingContext();

        return array_map(
            fn (ShippingService $service): array => [
                'provider' => $service->provider,
                'service_code' => $service->serviceCode,
                'service_name' => $service->serviceName,
            ],
            new ListShippingServicesAction($ctx->app, $ctx->company)->execute()
        );
    }

    public function quotes(mixed $root, array $request): array
    {
        $context = new ResolveShippingContextAction(
            app: app(Apps::class),
            user: auth()->user(),
            branch: app()->bound(CompaniesBranches::class) ? app(CompaniesBranches::class) : null,
        )->executeOrFail();
        $cart = app('cart')->session(app(AppEnums::KANVAS_IDENTIFIER->getValue()));

        $quotes = new GetCartShippingQuotesAction(
            app: $context->app,
            company: $context->company,
            region: $context->region,
            cart: $cart,
            destination: ShippingDestination::forInput($request['destination']),
        )->execute();

        return array_map(
            fn (ShippingQuote $quote): array => [
                'provider' => $quote->provider,
                'service_code' => $quote->serviceCode,
                'service_name' => $quote->serviceName,
                'amount' => $quote->amount,
                'currency' => $quote->currency,
                'transit_min_days' => $quote->transitMinDays,
                'transit_max_days' => $quote->transitMaxDays,
            ],
            $quotes
        );
    }
}
