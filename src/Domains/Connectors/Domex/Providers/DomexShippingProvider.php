<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Domex\Providers;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\Connectors\Domex\Enums\ConfigurationEnum;
use Kanvas\Souk\Shipping\Contracts\ShippingRateProviderInterface;
use Kanvas\Souk\Shipping\Contracts\ShippingServiceCatalogInterface;
use Kanvas\Souk\Shipping\DataTransferObject\ShipmentRequest;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingQuote;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingService;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Override;

class DomexShippingProvider implements ShippingRateProviderInterface, ShippingServiceCatalogInterface
{
    public const string NAME = 'domex';
    public const string COUNTRY_CODE = 'DO';
    public const string CURRENCY = 'DOP';

    public function __construct(private readonly AppInterface $app, private readonly CompanyInterface $company)
    {
    }

    #[Override]
    public function name(): string
    {
        return self::NAME;
    }

    #[Override]
    public function integration(): ?IntegrationsEnum
    {
        return IntegrationsEnum::DOMEX;
    }

    #[Override]
    public function supports(ShipmentRequest $request): bool
    {
        return strcasecmp((string) $request->destinationCountry->code, self::COUNTRY_CODE) === 0
            && $request->parcels->count() > 0
            && ConfigurationEnum::services($this->company) !== [];
    }

    #[Override]
    public function quote(ShipmentRequest $request): array
    {
        if (! $this->supports($request)) {
            return [];
        }

        return array_map(
            fn (ShippingService $service): ShippingQuote => new ShippingQuote(
                provider: self::NAME,
                serviceCode: $service->serviceCode,
                serviceName: $service->serviceName,
                amount: 0.0,
                currency: self::CURRENCY,
            ),
            $this->services()
        );
    }

    #[Override]
    public function services(): array
    {
        return array_map(
            fn (array $service): ShippingService => new ShippingService(
                provider: self::NAME,
                serviceCode: (string) $service['code'],
                serviceName: (string) ($service['name'] ?? $service['code']),
            ),
            ConfigurationEnum::services($this->company)
        );
    }
}
