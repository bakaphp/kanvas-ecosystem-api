<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Queries;

use App\GraphQL\Concerns\ResolvesActingContext;
use App\GraphQL\Concerns\ResolvesShippingContext;
use Baka\Contracts\CompanyInterface;
use Kanvas\Apps\Models\Apps;
use Kanvas\Enums\AppEnums;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Regions\Models\Regions;
use Kanvas\Regions\Services\RegionResolutionService;
use Kanvas\Souk\Shipping\Actions\GetCartShippingQuotesAction;
use Kanvas\Souk\Shipping\Actions\ListShippingServicesAction;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingQuote;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingService;
use Kanvas\Souk\Shipping\Tiers\Actions\GetCartShippingTierQuotesAction;
use Kanvas\Souk\Shipping\Tiers\Actions\PreviewShippingTierOfferAction;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierOfferPreview;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierPricing;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierQuote;

class ShippingQuery
{
    use ResolvesActingContext;
    use ResolvesShippingContext;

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
        $context = $this->shippingContext();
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

    public function tierQuotes(mixed $root, array $request): array
    {
        $context = $this->shippingContext();
        $cart = app('cart')->session(app(AppEnums::KANVAS_IDENTIFIER->getValue()));

        $tierQuotes = new GetCartShippingTierQuotesAction(
            app: $context->app,
            company: $context->company,
            region: $context->region,
            cart: $cart,
            destination: ShippingDestination::forInput($request['destination']),
        )->execute();

        return array_map(
            fn (ShippingTierQuote $tierQuote): array => [
                'tier' => $tierQuote->tier->code,
                'tier_name' => $tierQuote->tier->name,
                'amount' => $tierQuote->customerAmount,
                'currency' => $tierQuote->currency(),
                'transit_min_days' => $tierQuote->quote->transitMinDays,
                'transit_max_days' => $tierQuote->quote->transitMaxDays,
            ],
            $tierQuotes
        );
    }

    public function previewTierOffer(mixed $root, array $request): array
    {
        $ctx = $this->actingContext();
        $input = $request['input'];

        $preview = new PreviewShippingTierOfferAction(
            app: $ctx->app,
            company: $ctx->company,
            region: $this->previewRegion($ctx->app, $ctx->company, $input['region_id'] ?? null),
            pricing: ShippingTierPricing::fromInput($input),
            services: $input['services'],
            referenceWeight: (float) ($input['reference_weight'] ?? 1),
            destination: ShippingDestination::forInput($input['destination']),
        )->execute();

        return $this->previewResponse($preview);
    }

    private function previewRegion(Apps $app, CompanyInterface $company, mixed $regionId): Regions
    {
        if ($regionId === null) {
            return new RegionResolutionService($app)->forCompany($company)
                ?? throw new ValidationException('No default region configured for this company: send region_id');
        }

        return Regions::query()
            ->fromApp($app->getId())
            ->whereIn('companies_id', [AppEnums::GLOBAL_COMPANY_ID->getValue(), $company->getId()])
            ->notDeleted()
            ->findOrFail((int) $regionId);
    }

    private function previewResponse(ShippingTierOfferPreview $preview): array
    {
        $chosenService = $preview->chosenService();
        $services = [];

        foreach ($preview->quotesByService as $service => $quote) {
            $services[] = [
                'service' => $service,
                'service_name' => $quote?->serviceName,
                'carrier_amount' => $quote?->amount,
                'currency' => $quote?->currency,
                'transit_min_days' => $quote?->transitMinDays,
                'transit_max_days' => $quote?->transitMaxDays,
                'chosen' => strtolower((string) $service) === $chosenService,
            ];
        }

        return [
            'currency' => $preview->currency,
            'services' => $services,
            'chosen_service' => $chosenService,
            'carrier_amount' => $preview->choice?->quote->amount,
            'customer_amount' => $preview->choice?->customerAmount,
            'margin' => $preview->margin(),
        ];
    }
}
