<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Dhl\Activities;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Connectors\Dhl\Actions\CreateDhlShipmentAction;
use Kanvas\Connectors\Dhl\Enums\CustomFieldEnum;
use Kanvas\Connectors\Dhl\Exceptions\DhlBookingException;
use Kanvas\Souk\Orders\Actions\SendOrderEmailsAction;
use Kanvas\Souk\Orders\Enums\DeliveryOrderStatusEnum;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Contracts\WorkflowActivityInterface;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;
use Override;
use Throwable;

#[WorkflowAction(
    name: 'DHL Create Shipment',
    description: 'Books a DHL Express shipment for a DHL order that reached ready-for-dispatch: replays the applied quote, '
        . 'stores the tracking number, tracking link and label on the order, and moves it to dispatched; the customer email comes from the delivery order status notice.',
    integration: IntegrationsEnum::DHL,
)]
class CreateDhlShipmentActivity extends KanvasActivity implements WorkflowActivityInterface
{
    public const string OWNER_FAILURE_TEMPLATE = 'owner-order-booking-failed';

    #[Override]
    public function execute(Model $order, AppInterface $app, array $params = []): array
    {
        $this->overwriteAppService($app);

        return $this->executeIntegration(
            entity: $order,
            app: $app,
            integration: IntegrationsEnum::DHL,
            additionalParams: $params,
            integrationOperation: function (Model $order, AppInterface $app, mixed $integrationCompany, array $additionalParams): array {
                if (($additionalParams['to_status'] ?? null) !== DeliveryOrderStatusEnum::READY_FOR_DISPATCH->value) {
                    return ['order' => $order->getId(), 'status' => 'skipped', 'message' => 'Not a ready-for-dispatch transition'];
                }

                $cycleId = $order->getLastTransition()?->getId();

                try {
                    return new CreateDhlShipmentAction($order)->execute();
                } catch (DhlBookingException $exception) {
                    return $this->failBooking(
                        $order,
                        $exception,
                        $cycleId,
                        $additionalParams['from_status'] ?? null
                    );
                } catch (Throwable $exception) {
                    report($exception);

                    return $this->failBooking($order, DhlBookingException::unconfirmed($exception->getMessage()), $cycleId);
                }
            },
            company: $order->company,
        );
    }

    private function failBooking(
        Model $order,
        DhlBookingException $exception,
        ?int $cycleId,
        ?string $fromStatus = null
    ): array {
        $revertedTo = $exception->mayExistAtDhl()
            ? null
            : $this->revertRefusedBooking($order, $fromStatus ?? DeliveryOrderStatusEnum::CONFIRMED->value, $cycleId);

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

    private function revertRefusedBooking(Model $order, string $toStatus, ?int $cycleId): ?string
    {
        $lock = CreateDhlShipmentAction::bookingLock($order);

        if (! $lock->get()) {
            return null;
        }

        try {
            if ($order->get(CustomFieldEnum::BOOKING_STATE->value) !== null) {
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
