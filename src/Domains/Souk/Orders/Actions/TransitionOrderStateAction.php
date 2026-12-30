<?php

namespace Kanvas\Souk\Orders\Actions;

use Exception;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Orders\Models\OrderItem;
use Kanvas\Souk\Orders\Models\OrderStatus;
use Kanvas\Souk\Orders\Models\OrderTransitionHistory;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Shipping\Details\Actions\CloseOrderShipmentsAction;
use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\WorkflowEnum;
use RuntimeException;
use Throwable;

class TransitionOrderStateAction
{
    public function __construct(
        protected Order $order,
        protected Users $user,
        protected ?OrderStatus $newOrderStatus = null,
        protected bool $forceCancel = false,
        protected bool $revert = false,
    ) {
    }

    public function execute(bool $processQuietly = false, ?string $customDate = null): array
    {
        $currentOrderStatus = $this->order->orderStatus;

        if (! $currentOrderStatus) {
            if ($processQuietly) {
                return [
                    'status' => 'error',
                    'message' => "Order status not found for order {$this->order->orderType->name}",
                ];
            }

            throw new Exception("Order status not found for order {$this->order->orderType->name}");
        }

        $orderStatusTransitions = $currentOrderStatus->fromTransitions()
            ->where('from_status_id', $currentOrderStatus->id)
            ->where('to_status_id', $this->newOrderStatus->id)
            ->first();

        $forcible = ($this->revert || ($this->forceCancel && $this->newOrderStatus->slug === CancelOrderAction::CANCELLED_STATUS_SLUG))
            && $this->newOrderStatus->id !== $currentOrderStatus->id;

        if (! $orderStatusTransitions && ! $forcible) {
            if ($processQuietly) {
                return [
                    'status' => 'error',
                    'message' => "The status {$this->newOrderStatus->name} is not a valid transition from {$currentOrderStatus->name}",
                ];
            }

            throw new Exception("The status {$this->newOrderStatus->name} is not a valid transition from {$currentOrderStatus->name}");
        }

        if (! $this->revert && $this->order->orderType->capturesOnStatus($this->newOrderStatus->slug)) {
            try {
                new CaptureOrderPaymentsOnTransitionAction($this->order)->execute();
            } catch (RuntimeException $e) {
                if ($processQuietly) {
                    return ['status' => 'error', 'message' => $e->getMessage()];
                }

                throw $e;
            }
        }

        try {
            $transitioned = false;

            DB::connection('commerce')->transaction(function () use ($orderStatusTransitions, $currentOrderStatus, $customDate, &$transitioned) {
                $locked = Order::lockForUpdate()->find($this->order->id);

                if ($locked->order_status_id !== $currentOrderStatus->id) {
                    return;
                }

                $transitioned = true;

                $openTransitions = OrderTransitionHistory::where('order_id', $this->order->id)
                    ->where(
                        fn ($query) => $query->whereNull('ended_at')->orWhere('is_current', true)
                    )
                    ->get();

                $closedAt = $customDate ? Carbon::parse($customDate) : Carbon::now();

                foreach ($openTransitions as $openTransition) {
                    $openTransition->updateQuietly([
                        'is_current' => false,
                        'ended_at' => $closedAt,
                        'duration_in_seconds' => $openTransition->changed_at->diffInSeconds($closedAt),
                        'ended_by' => $this->user->getId(),
                    ]);
                }

                $attributes = ['order_status_id' => $this->newOrderStatus->id];

                if ($this->newOrderStatus->slug === PaymentStatusEnum::PAID->value) {
                    $attributes['payment_status'] = PaymentStatusEnum::PAID->value;
                    $attributes['paid_at'] = $this->order->paid_at ?? $closedAt;
                }

                $this->order->updateQuietly($attributes);

                OrderTransitionHistory::create([
                    'apps_id' => $this->order->apps_id,
                    'companies_id' => $this->order->companies_id,
                    'transition_id' => $orderStatusTransitions?->id,
                    'order_id' => $this->order->id,
                    'from_status_id' => $currentOrderStatus->id,
                    'to_status_id' => $this->newOrderStatus->id,
                    'description' => 'Order status ' . ($this->revert ? 'reverted' : ($orderStatusTransitions ? 'changed' : 'forced'))
                        . " from {$currentOrderStatus->slug} to {$this->newOrderStatus->slug}",
                    'metadata' => is_array($this->order->metadata) ? json_encode($this->order->metadata) : $this->order->metadata,
                    'is_current' => true,
                    'changed_at' => $closedAt,
                    'changed_by' => $this->user->getId(),
                    ...$this->amountSnapshot(),
                ]);
            });

            if ($transitioned && ! $this->revert) {
                $this->fulfillOnStatus();
                $this->closeShipments($customDate ? Carbon::parse($customDate) : Carbon::now());
                $this->fireWorkflow($currentOrderStatus);
            }

            return [
                'status' => 'success',
                'message' => 'Order status transitioned successfully',
                'transitioned' => $transitioned,
            ];
        } catch (Exception $e) {
            if ($processQuietly) {
                return [
                    'status' => 'error',
                    'message' => 'Failed to transition order status: ' . $e->getMessage(),
                ];
            }

            throw $e;
        }
    }

    public function setInitialState(): void
    {
        $defaultStatus = $this->order->orderType->defaultStatus;

        if (! $defaultStatus) {
            return;
        }

        $this->order->order_status_id = $defaultStatus->id;
        $this->order->saveOrFail();
        $this->newOrderStatus = $defaultStatus;

        OrderTransitionHistory::create([
            'apps_id' => $this->order->apps_id,
            'companies_id' => $this->order->companies_id,
            'order_id' => $this->order->id,
            'transition_id' => null,
            'from_status_id' => null,
            'to_status_id' => $defaultStatus->id,
            'metadata' => is_array($this->order->metadata) ? json_encode($this->order->metadata) : $this->order->metadata,
            'is_current' => true,
            'changed_at' => now(),
            'changed_by' => $this->user->getId(),
            ...$this->amountSnapshot(),
        ]);

        $this->fireWorkflow(null);
    }

    private function amountSnapshot(): array
    {
        return [
            'total_gross_amount' => (float) $this->order->total_gross_amount,
            'discount_amount' => (float) $this->order->discount_amount,
            'total_net_amount' => (float) $this->order->total_net_amount,
            'items_snapshot' => $this->order->allItems()->get()->map(fn (OrderItem $item) => [
                'order_item_id' => $item->id,
                'variant_id' => $item->variant_id,
                'product_name' => $item->product_name,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price_net_amount,
            ])->all(),
        ];
    }

    private function fulfillOnStatus(): void
    {
        if ($this->order->isFulfilled() || ! $this->order->orderType->fulfillsOnStatus($this->newOrderStatus->slug)) {
            return;
        }

        $this->order->fulfill();
    }

    private function closeShipments(Carbon $closedAt): void
    {
        $status = ShippingStatusEnum::tryFrom((string) $this->newOrderStatus->slug);

        if ($status?->isFinal() !== true) {
            return;
        }

        try {
            new CloseOrderShipmentsAction($this->order, $status, $closedAt)->execute();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function fireWorkflow($currentOrderStatus): void
    {
        $this->order->fireWorkflow(
            WorkflowEnum::STATUS_TRANSITION->value,
            true,
            [
                'app' => $this->order->app,
                'from_status' => $currentOrderStatus?->slug,
                'to_status' => $this->newOrderStatus->slug,
                'who' => $this->user,
            ]
        );
    }
}
