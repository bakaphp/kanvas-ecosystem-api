<?php

declare(strict_types=1);

namespace Kanvas\Souk\Orders\Actions;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Event\Events\Actions\ResourceScheduleValidator;
use Kanvas\Exceptions\ModelNotFoundException as ExceptionsModelNotFoundException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Souk\Enums\ConfigurationEnum;
use Kanvas\Souk\Orders\DataTransferObject\Order;
use Kanvas\Souk\Orders\Models\Order as ModelsOrder;
use Kanvas\Souk\Orders\Models\OrderTypes;
use Kanvas\Souk\Orders\Notifications\NewOrderNotification;
use Kanvas\Souk\Orders\Notifications\NewOrderStoreOwnerNotification;
use Kanvas\Souk\Orders\Validations\DuplicatedMetadata;
use Kanvas\Souk\Orders\Validations\UniqueOrderNumber;
use Kanvas\Souk\Payments\Actions\CreatePaymentAction;
use Kanvas\Users\Services\UserRoleNotificationService;
use Kanvas\Workflow\Enums\WorkflowEnum;

class CreateOrderAction
{
    private const array PAYMENT_METADATA_KEYS = [
        'payment_methods_id',
        'payment_method_type',
        'payment_date',
        'concept',
        'currency',
        'use_hold',
        'idempotency_key',
    ];

    public bool $runWorkflow = true;

    private ?OrderTypes $resolvedOrderType = null;
    public bool $sendNotifications = true;
    private bool $enforceVariantCapacity = true;

    public function __construct(
        protected Order $orderData
    ) {
    }

    public function execute(): ModelsOrder
    {
        $lockKey = new DuplicatedMetadata(
            $this->orderData->app,
            $this->orderData->company,
            $this->resolveOrderType(),
        )->lockKey($this->orderData->metadata);

        if ($lockKey === null) {
            return $this->createOrderHoldingSlotLocks();
        }

        $lock = Cache::lock($lockKey, 30);

        try {
            $lock->block(10);
        } catch (LockTimeoutException) {
            throw new ValidationException('Another order for this record is being created. Please try again.');
        }

        try {
            return $this->createOrderHoldingSlotLocks();
        } finally {
            $lock->release();
        }
    }

    private function createOrder(): ModelsOrder
    {
        $orderId = DB::connection('commerce')->transaction(function () {
            // Lock the table for uniqueness check
            $existingOrder = ModelsOrder::where([
                'apps_id' => $this->orderData->app->getId(),
                'companies_id' => $this->orderData->company->getId(),
                'order_number' => $this->orderData->orderNumber,
            ])->lockForUpdate()->first();

            if ($existingOrder) {
                throw new ValidationException('Order number already exists');
            }

            // Additional validation
            $validator = Validator::make(
                [
                    'order_number' => $this->orderData->orderNumber,
                    'metadata' => $this->orderData->metadata,
                ],
                [
                    'order_number' => new UniqueOrderNumber($this->orderData->app, $this->orderData->company, $this->orderData->region),
                    'metadata' => new DuplicatedMetadata(
                        $this->orderData->app,
                        $this->orderData->company,
                        $this->orderData->app->get(ConfigurationEnum::VALIDATE_METADATA_DUPLICATED_ENABLED->value) ? $this->resolveOrderType() : null,
                    ),
                ]
            );

            if ($validator->fails()) {
                throw new ValidationException($validator->messages()->__toString());
            }

            // Validate product companies are active
            new ValidateProductCompaniesAction($this->orderData->items)->execute();

            $this->validateScheduleAvailability();

            $order = new ModelsOrder();
            $order->apps_id = $this->orderData->app->getId();
            $order->region_id = $this->orderData->region->getId();
            $order->companies_id = $this->orderData->company->getId();
            $order->people_id = $this->orderData->people->getId();
            $order->users_id = $this->orderData->user->getId();
            $order->user_email = $this->orderData->email;
            $order->user_phone = $this->orderData->phone;
            $order->token = $this->orderData->token;
            $order->order_number = $this->orderData->orderNumber;
            $order->shipping_address_id = $this->orderData?->shippingAddress?->getId() ?? null;
            $order->billing_address_id = $this->orderData?->billingAddress?->getId() ?? null;
            $order->total_gross_amount = $this->orderData->total;
            $order->total_net_amount = $this->orderData->total - $this->orderData->taxes + ($this->orderData->chargeShipping ? $this->orderData->totalShipping : 0.0);
            $order->shipping_price_gross_amount = $this->orderData->totalShipping;
            $order->shipping_price_net_amount = $this->orderData->totalShipping;
            $order->discount_amount = $this->orderData->totalDiscount;
            $order->tax_amount = $this->orderData->taxes;
            $order->status = $this->orderData->status;
            $order->shipping_method_name = $this->orderData->shippingMethod;
            $order->estimate_shipping_date = $this->orderData->estimateShippingDate;
            $order->fulfillment_status = $this->orderData->fulfillmentStatus;
            $order->weight = $this->orderData->weight;
            $order->checkout_token = $this->orderData->checkoutToken;
            $order->currency = $this->orderData->currency->code;
            $order->metadata = $this->orderData->metadata;
            $order->payment_gateway_names = $this->orderData->paymentGatewayName;
            $order->language_code = $this->orderData->languageCode;
            $order->reference = $this->orderData->reference;
            $order->parent_id = $this->orderData->parent?->getId() ?? null;
            $order->ip_address = $this->orderData->ipAddress;
            $order->saveOrFail();

            $order->addItems($this->orderData->items);

            // Sync provider companies to order_providers pivot table
            new SyncOrderProvidersAction($order)->execute();

            if ($this->orderData->items->first()->channelId) {
                $order->setChannelId($this->orderData->items->first()->channelId);
            }

            if ($this->orderData->orderType) {
                $order->setOrderType($this->orderData->orderType);
                new TransitionOrderStateAction($order, $this->orderData->user, $order->orderStatus)->setInitialState();
            }

            if ($order->metadata && isset($order->metadata['data']['payment_methods_id'])) {
                new CreatePaymentAction($order, $this->orderData->user)->execute(
                    Arr::only($order->metadata['data'], self::PAYMENT_METADATA_KEYS)
                );
            }

            // Run after commit
            DB::afterCommit(function () use ($order) {
                if ($this->runWorkflow) {
                    $order->fireWorkflow(
                        WorkflowEnum::CREATED->value,
                        true,
                        [
                            'app' => $this->orderData->app,
                        ]
                    );

                    // $this->simulateWorkflow($order);
                }

                if (! $this->sendNotifications) {
                    return;
                }

                try {
                    $order->user->notify(new NewOrderNotification($order, [
                        'app' => $this->orderData->app,
                        'company' => $this->orderData->company,
                    ]));
                } catch (ModelNotFoundException | ExceptionsModelNotFoundException $e) {
                    // Handle notification failure
                }

                try {
                    /**
                     * @todo move to workflow
                     */
                    UserRoleNotificationService::notify(
                        RolesEnums::OWNER->value,
                        new NewOrderStoreOwnerNotification(
                            $order,
                            [
                                'app' => $this->orderData->app,
                                'company' => $this->orderData->company,
                            ]
                        ),
                        $this->orderData->app
                    );
                } catch (ModelNotFoundException | ExceptionsModelNotFoundException $e) {
                    // Handle admin notification failure
                }
            });

            return $order->id;
        });

        // we need to fetch the data since workflow is run after commit and refresh would not work
        return ModelsOrder::findOrFail($orderId);
    }

    public function disableWorkflow(): self
    {
        $this->runWorkflow = false;

        return $this;
    }

    public function skipVariantCapacityCheck(): self
    {
        $this->enforceVariantCapacity = false;

        return $this;
    }

    public function disableNotifications(): self
    {
        $this->sendNotifications = false;

        return $this;
    }

    private function validateScheduleAvailability(): void
    {
        $startAt = $this->orderData->metadata['data']['start_at'] ?? null;

        if ($startAt === null) {
            return;
        }

        $startTime = Carbon::parse($startAt);

        foreach ($this->orderData->items as $item) {
            ResourceScheduleValidator::validateResourceAvailability($item->variant, $startTime);
        }
    }

    private function resolveOrderType(): ?OrderTypes
    {
        if (! $this->orderData->orderType) {
            return null;
        }

        return $this->resolvedOrderType ??= OrderTypes::where('name', $this->orderData->orderType)
            ->where('apps_id', $this->orderData->app->getId())
            ->where(function ($q) {
                $q->where('companies_id', $this->orderData->company->getId())
                  ->orWhere('companies_id', 0);
            })
            ->orderByRaw('CASE WHEN companies_id = 0 THEN 1 ELSE 0 END')
            ->first();
    }

    private function createOrderHoldingSlotLocks(): ModelsOrder
    {
        $capacityLimitedVariants = $this->resolveCapacityLimitedVariants();
        $heldLocks = [];

        try {
            foreach ($capacityLimitedVariants as $variant) {
                $heldLocks[] = $this->acquireSlotLock($variant);
                $this->assertSlotAvailable($variant);
            }

            return $this->createOrder();
        } finally {
            foreach ($heldLocks as $heldLock) {
                $heldLock->release();
            }
        }
    }

    private function resolveCapacityLimitedVariants(): array
    {
        if (! $this->enforceVariantCapacity || ! $this->resolveOrderType()?->isExpirable()) {
            return [];
        }

        $variants = [];

        foreach ($this->orderData->items as $item) {
            $variant = $item->variant;

            if (! $variant) {
                continue;
            }

            if (! ($variant->variantWarehouses()->first()?->max_capacity > 0)) {
                continue;
            }

            $variants[$variant->getId()] = $variant;
        }

        ksort($variants);

        return array_values($variants);
    }

    private function acquireSlotLock(Variants $variant): Lock
    {
        $lock = Cache::lock('slot_availability:' . $variant->getId(), 30);

        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            throw new ValidationException(
                "Could not verify slot availability for {$variant->name}. Please try again."
            );
        }

        return $lock;
    }

    private function assertSlotAvailable(Variants $variant): void
    {
        $slotData = new GetSlotAvailabilityAction($variant, $this->orderData->app)->execute();

        if ($slotData->availableCapacity <= 0) {
            throw new ValidationException(
                "No available slots for {$variant->name}. Current availability: 0."
            );
        }
    }
}
