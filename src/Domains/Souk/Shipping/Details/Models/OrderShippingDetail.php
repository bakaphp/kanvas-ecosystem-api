<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Details\Models;

use Baka\Support\Money;
use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Kanvas\Souk\Models\BaseModel;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRule;
use Kanvas\Souk\Shipping\Support\ShippingServiceKey;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;
use Override;

/**
 * @property int $id
 * @property string $uuid
 * @property int $apps_id
 * @property int $companies_id
 * @property int $orders_id
 * @property int|null $shipping_tiers_id
 * @property int|null $shipping_tier_offers_id
 * @property string $shipping_service
 * @property string $customer_amount
 * @property string|null $carrier_amount
 * @property string $currency
 * @property int|null $free_shipping_rules_id
 * @property string|null $free_shipping_reason
 * @property string|null $tracking_number
 * @property string|null $tracking_url
 * @property ShippingStatusEnum $status
 * @property Carbon|null $booked_at
 * @property Carbon|null $delivered_at
 * @property string|null $carrier_charge
 * @property bool $is_deleted
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class OrderShippingDetail extends BaseModel
{
    use UuidTrait;

    protected $table = 'order_shipping_details';

    protected array $nervousSystemEventTypes = [];

    protected $guarded = [];

    protected $attributes = [
        'status' => 'pending',
    ];

    #[Override]
    protected function casts(): array
    {
        return [
            'customer_amount' => 'decimal:2',
            'carrier_amount' => 'decimal:2',
            'carrier_charge' => 'decimal:2',
            'status' => ShippingStatusEnum::class,
            'booked_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'orders_id');
    }

    public function tier(): BelongsTo
    {
        return $this->belongsTo(ShippingTier::class, 'shipping_tiers_id');
    }

    public function freeShippingRule(): BelongsTo
    {
        return $this->belongsTo(FreeShippingRule::class, 'free_shipping_rules_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(OrderShippingEvent::class, 'order_shipping_details_id')
            ->orderBy('occurred_at')
            ->orderBy('id');
    }

    public function lockAndRefresh(): void
    {
        self::query()->whereKey($this->getId())->lockForUpdate()->first(['id']);

        $this->refresh();
    }

    public function wasClosedByCarrier(): bool
    {
        return $this->events->contains(
            fn (OrderShippingEvent $event): bool => $event->is_mapped && $event->status->isFinal()
        );
    }

    public function margin(): ?float
    {
        if ($this->carrier_amount === null) {
            return null;
        }

        return Money::cents(Money::of($this->customer_amount)->minus(Money::of($this->carrier_amount)));
    }

    public function carrier(): Attribute
    {
        return Attribute::get(fn (): string => ShippingServiceKey::providerOf($this->shipping_service));
    }
}
