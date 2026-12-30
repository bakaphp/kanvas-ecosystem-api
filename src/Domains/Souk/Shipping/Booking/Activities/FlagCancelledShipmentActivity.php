<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Booking\Activities;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Souk\Orders\Actions\SendOrderEmailsAction;
use Kanvas\Souk\Orders\Enums\DeliveryOrderStatusEnum;
use Kanvas\Souk\Shipping\Booking\Contracts\ShippingCarrier;
use Kanvas\Souk\Shipping\Booking\Enums\BookingStateEnum;
use Kanvas\Workflow\Contracts\WorkflowActivityInterface;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;
use Override;

abstract class FlagCancelledShipmentActivity extends KanvasActivity implements WorkflowActivityInterface
{
    public const string MANUAL_REVIEW_TEMPLATE = 'owner-order-manual-review';

    abstract protected function integration(): IntegrationsEnum;

    abstract protected function carrier(): ShippingCarrier;

    #[Override]
    public function execute(Model $order, AppInterface $app, array $params = []): array
    {
        $this->overwriteAppService($app);

        return $this->executeIntegration(
            entity: $order,
            app: $app,
            integration: $this->integration(),
            additionalParams: $params,
            integrationOperation: function (
                Model $order,
                AppInterface $app,
                mixed $integrationCompany,
                array $additionalParams
            ): array {
                if (($additionalParams['to_status'] ?? null) !== DeliveryOrderStatusEnum::CANCELLED->value) {
                    return $this->skipped($order, 'Not a cancelled transition');
                }

                $carrier = $this->carrier();

                if ($order->get($carrier->bookingStateField()) !== BookingStateEnum::BOOKED->value) {
                    return $this->skipped($order, 'The shipment was never booked');
                }

                $order->set($carrier->bookingStateField(), BookingStateEnum::MANUAL_REVIEW->value);

                new SendOrderEmailsAction(
                    $order,
                    self::MANUAL_REVIEW_TEMPLATE,
                    ['tracking_number' => $order->tracking_client_id, 'carrier' => $carrier->provider()],
                    ['mail'],
                )->execute();

                return ['order' => $order->getId(), 'status' => 'success', 'flagged' => true];
            },
            company: $order->company,
        );
    }

    private function skipped(Model $order, string $reason): array
    {
        return ['order' => $order->getId(), 'status' => 'skipped', 'message' => $reason];
    }
}
