<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Booking\Activities;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Souk\Orders\Actions\SendOrderEmailsAction;
use Kanvas\Souk\Orders\Enums\DeliveryOrderStatusEnum;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Booking\Actions\BookShipmentAction;
use Kanvas\Souk\Shipping\Booking\Contracts\ShippingCarrier;
use Kanvas\Souk\Shipping\Booking\Exceptions\ShippingBookingException;
use Kanvas\Workflow\Contracts\WorkflowActivityInterface;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;
use Override;
use Throwable;

abstract class BookShipmentActivity extends KanvasActivity implements WorkflowActivityInterface
{
    public const string OWNER_FAILURE_TEMPLATE = 'owner-order-booking-failed';

    abstract protected function integration(): IntegrationsEnum;

    abstract protected function carrier(Order $order): ShippingCarrier;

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
                if (($additionalParams['to_status'] ?? null) !== DeliveryOrderStatusEnum::READY_FOR_DISPATCH->value) {
                    return $this->skipped($order, 'Not a ready-for-dispatch transition');
                }

                $carrier = $this->carrier($order);
                $cycleId = $order->getLastTransition()?->getId();

                try {
                    return new BookShipmentAction($carrier, $order)->execute();
                } catch (ShippingBookingException $exception) {
                    return $this->failBooking(
                        $carrier,
                        $order,
                        $exception,
                        $cycleId,
                        $additionalParams['from_status'] ?? null
                    );
                } catch (Throwable $exception) {
                    report($exception);

                    return $this->failBooking(
                        $carrier,
                        $order,
                        $carrier->exceptionClass()::unconfirmed($exception->getMessage()),
                        $cycleId
                    );
                }
            },
            company: $order->company,
        );
    }

    private function skipped(Model $order, string $reason): array
    {
        return ['order' => $order->getId(), 'status' => 'skipped', 'message' => $reason];
    }

    private function failBooking(
        ShippingCarrier $carrier,
        Order $order,
        ShippingBookingException $exception,
        ?int $cycleId,
        ?string $fromStatus = null
    ): array {
        $revertedTo = $exception->mayExistAtCarrier()
            ? null
            : $this->revertRefusedBooking(
                $carrier,
                $order,
                $fromStatus ?? DeliveryOrderStatusEnum::CONFIRMED->value,
                $cycleId
            );

        new SendOrderEmailsAction(
            $order,
            self::OWNER_FAILURE_TEMPLATE,
            ['reason' => $exception->getMessage()],
            ['mail'],
        )->execute();

        return $this->failWorkflow([
            'order' => $order->getId(),
            'message' => $exception->getMessage(),
            'reverted_to' => $revertedTo,
        ]);
    }

    private function revertRefusedBooking(
        ShippingCarrier $carrier,
        Order $order,
        string $toStatus,
        ?int $cycleId
    ): ?string {
        $lock = BookShipmentAction::lock($carrier, $order);

        if (! $lock->get()) {
            return null;
        }

        try {
            if ($order->get($carrier->bookingStateField()) !== null) {
                return null;
            }

            if ($order->getLastTransition()?->getId() !== $cycleId) {
                return null;
            }

            $reverted = $order->revertToStatus(
                $order->company->user,
                $toStatus,
                DeliveryOrderStatusEnum::READY_FOR_DISPATCH->value
            );

            return $reverted ? $toStatus : null;
        } finally {
            $lock->release();
        }
    }
}
