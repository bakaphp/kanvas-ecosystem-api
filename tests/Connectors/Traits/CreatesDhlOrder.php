<?php

declare(strict_types=1);

namespace Tests\Connectors\Traits;

use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Dhl\Handlers\DhlHandler;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Orders\Enums\DeliveryOrderStatusEnum;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Tests\Souk\Concerns\CreatesDeliveryOrder;

trait CreatesDhlOrder
{
    use ConnectsIntegration;
    use CreatesDeliveryOrder;
    use FakesShipmentDocuments;
    use HasDhlConfiguration;

    protected function setUpDhlOrderStatuses(): void
    {
        $this->setUpDeliveryOrderStatuses();
    }

    protected function connectDhlIntegration(Companies $company, Regions $region): IntegrationsCompany
    {
        return $this->connectIntegration($company, $region, IntegrationsEnum::DHL, DhlHandler::class);
    }

    protected function dhlOrder(
        Companies $company,
        string $statusSlug,
        array $overrides = [],
        bool $withAddress = true
    ): Order {
        return $this->deliveryOrder(
            $company,
            $statusSlug,
            ['metadata' => ['shipping' => $this->dhlShippingMetadata()], ...$overrides],
            $withAddress
        );
    }

    protected function dhlShippingMetadata(array $meta = []): array
    {
        return [
            'provider' => 'dhl',
            'service' => 'N',
            'quoted_amount' => 842.5,
            'currency' => 'DOP',
            'quoted_at' => now()->toIso8601String(),
            'booking_meta' => $meta + ['product_code' => 'N', 'local_product_code' => 'N', 'signature_code' => 'SD'],
        ];
    }

    protected function readyForDispatch(): string
    {
        return DeliveryOrderStatusEnum::READY_FOR_DISPATCH->value;
    }
}
