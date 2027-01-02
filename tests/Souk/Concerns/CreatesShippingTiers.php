<?php

declare(strict_types=1);

namespace Tests\Souk\Concerns;

use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Currencies\Models\Currencies;
use Kanvas\Locations\Models\Countries;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingQuote;
use Kanvas\Souk\Shipping\Providers\ShippingProviderFactory;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOfferDestination;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOfferPrice;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Models\Integrations;
use Tests\Souk\Support\FakeShippingRateProvider;

trait CreatesShippingTiers
{
    protected function fakeShippingProviders(array $names): void
    {
        FakeShippingRateProvider::reset();
        Cache::flush();
        Countries::firstOrCreate(['code' => 'us'], ['name' => 'United States']);

        foreach ($names as $name) {
            app()->bind("shipping_provider.{$name}", fn (): FakeShippingRateProvider => new FakeShippingRateProvider($name));
        }

        app()->instance(ShippingProviderFactory::API_PROVIDER_NAMES, $names);
    }

    protected function fakeCarrierQuote(
        string $provider,
        string $serviceCode,
        float $amount,
        string $currency = 'DOP',
        ?int $transitMinDays = null,
        ?int $transitMaxDays = null,
    ): ShippingQuote {
        return new ShippingQuote(
            provider: $provider,
            serviceCode: $serviceCode,
            serviceName: strtoupper($serviceCode),
            amount: $amount,
            currency: $currency,
            transitMinDays: $transitMinDays,
            transitMaxDays: $transitMaxDays,
            bookingMeta: ['product_code' => $serviceCode],
        );
    }

    protected function companyWithCarrierIntegration(): Companies
    {
        return $this->linkCarrierIntegration(Companies::factory()->create());
    }

    protected function linkCarrierIntegration(Companies $company): Companies
    {
        $integration = Integrations::firstOrCreate(
            ['name' => IntegrationsEnum::YUSEN->value],
            [
                'apps_id' => 0,
                'handler' => 'Kanvas\\Connectors\\Fixture\\Handlers\\FixtureHandler',
            ]
        );
        $link = IntegrationsCompany::create([
            'companies_id' => $company->getId(),
            'integrations_id' => $integration->getId(),
            'status_id' => 1,
            'region_id' => 1,
        ]);
        $link->is_active = 1;
        $link->is_deleted = 0;
        $link->saveQuietly();

        return $company;
    }

    protected function persistedRegion(Companies $company, string $currencyCode = 'DOP'): Regions
    {
        return Regions::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $company->getId(),
            'users_id' => 0,
            'name' => 'Region ' . uniqid(),
            'currency_id' => Currencies::where('code', $currencyCode)->firstOrFail()->getId(),
            'is_default' => 0,
            'is_deleted' => 0,
        ]);
    }

    protected function createShippingTier(
        Companies $company,
        string $code = 'standard',
        int $position = 1,
        bool $isActive = true,
    ): ShippingTier {
        return ShippingTier::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $company->getId(),
            'users_id' => 1,
            'code' => $code,
            'name' => ucfirst($code),
            'position' => $position,
            'is_active' => $isActive,
        ]);
    }

    protected function createShippingTierOffer(ShippingTier $tier, array $attributes = []): ShippingTierOffer
    {
        $tenant = [
            'apps_id' => $tier->apps_id,
            'companies_id' => $tier->companies_id,
            'users_id' => 1,
        ];
        $offer = ShippingTierOffer::create([
            ...$tenant,
            'shipping_tiers_id' => $tier->getId(),
            'services' => $attributes['services'] ?? ['fake-a:std'],
            'pricing_mode' => $attributes['pricing_mode'] ?? 'carrier',
            'markup_percent' => $attributes['markup_percent'] ?? null,
            'markup_amount' => $attributes['markup_amount'] ?? null,
            'markup_currency' => $attributes['markup_currency'] ?? null,
            'reference_weight' => $attributes['reference_weight'] ?? 1,
            'min_margin' => $attributes['min_margin'] ?? null,
            'min_margin_currency' => $attributes['min_margin_currency']
                ?? (isset($attributes['min_margin']) ? 'DOP' : null),
            'is_default' => $attributes['is_default'] ?? empty($attributes['destinations']),
        ]);

        foreach ($attributes['destinations'] ?? [] as $type => $values) {
            foreach ((array) $values as $value) {
                ShippingTierOfferDestination::create([
                    ...$tenant,
                    'shipping_tier_offers_id' => $offer->getId(),
                    'type' => $type,
                    'value' => (string) $value,
                ]);
            }
        }

        foreach ($attributes['prices'] ?? [] as $currency => $amount) {
            ShippingTierOfferPrice::create([
                ...$tenant,
                'shipping_tier_offers_id' => $offer->getId(),
                'currency' => $currency,
                'amount' => $amount,
            ]);
        }

        return $offer;
    }
}
