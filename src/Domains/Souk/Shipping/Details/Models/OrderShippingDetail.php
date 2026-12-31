<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Details\Models;

use Baka\Support\Money;
use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Kanvas\Souk\Models\BaseModel;
use Kanvas\Souk\Orders\Actions\CancelOrderAction;
use Kanvas\Souk\Orders\Enums\OrderStatusEnum;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Details\Actions\CloseOrderShipmentsAction;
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

    public const string CARRIER_SQL = "SUBSTRING_INDEX(order_shipping_details.shipping_service, ':', 1)";
    public const string SHIPPED_AT_SQL = 'COALESCE(order_shipping_details.booked_at,'
        . ' order_shipping_details.delivered_at, order_shipping_details.created_at)';

    private const array NOT_SHIPPED_STATUSES = [ShippingStatusEnum::PENDING, ShippingStatusEnum::CANCELLED];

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

    public function scopeOwedToCarrier(Builder $query): Builder
    {
        return $query->where(
            fn (Builder $query): Builder => $query
                ->whereNotNull('order_shipping_details.carrier_charge')
                ->orWhereDoesntHave('order', self::onlyCancelled(...))
        );
    }

    public function scopeWithoutReplacedQuotes(Builder $query): Builder
    {
        return $query->whereRaw('NOT (' . self::replacedQuoteSql('order_shipping_details') . ')');
    }

    public static function customerAmountSql(): string
    {
        $used = self::usedByCarrierSql('order_shipping_details');
        $usedSibling = self::usedByCarrierSql('earlier');
        $replaced = self::replacedQuoteSql('quote');

        return <<<SQL
            order_shipping_details.customer_amount + IF({$used}, COALESCE((
                SELECT SUM(quote.customer_amount)
                FROM order_shipping_details AS quote
                WHERE quote.orders_id = order_shipping_details.orders_id
                    AND quote.is_deleted = 0
                    AND {$replaced}
                    AND NOT EXISTS (
                        SELECT 1
                        FROM order_shipping_details AS earlier
                        WHERE earlier.orders_id = order_shipping_details.orders_id
                            AND earlier.id < order_shipping_details.id
                            AND earlier.is_deleted = 0
                            AND {$usedSibling}
                    )
            ), 0), 0)
            SQL;
    }

    private static function replacedQuoteSql(string $table): string
    {
        $used = self::usedByCarrierSql($table);
        $usedSibling = self::usedByCarrierSql('sibling');

        return <<<SQL
            NOT {$used} AND EXISTS (
                SELECT 1
                FROM order_shipping_details AS sibling
                WHERE sibling.orders_id = {$table}.orders_id
                    AND sibling.id <> {$table}.id
                    AND sibling.is_deleted = 0
                    AND {$usedSibling}
            )
            SQL;
    }

    private static function usedByCarrierSql(string $table): string
    {
        $orderCode = CloseOrderShipmentsAction::RAW_CODE;

        return <<<SQL
            ({$table}.booked_at IS NOT NULL OR EXISTS (
                SELECT 1
                FROM order_shipping_events AS event
                WHERE event.order_shipping_details_id = {$table}.id
                    AND event.raw_code <> '{$orderCode}'
            ))
            SQL;
    }

    public function scopeShipped(Builder $query): Builder
    {
        return $query->withoutReplacedQuotes()->where(
            fn (Builder $query): Builder => $query
                ->whereNotNull('order_shipping_details.booked_at')
                ->orWhereNotIn('order_shipping_details.status', self::NOT_SHIPPED_STATUSES)
        );
    }

    public function scopeNotShipped(Builder $query): Builder
    {
        return $query
            ->withoutReplacedQuotes()
            ->whereNull('order_shipping_details.booked_at')
            ->where('order_shipping_details.status', ShippingStatusEnum::PENDING);
    }

    public function scopeShippedFrom(Builder $query, ?Carbon $from): Builder
    {
        return $from === null
            ? $query
            : $query->whereRaw(self::SHIPPED_AT_SQL . ' >= ?', [$from->copy()->startOfDay()]);
    }

    public function scopeShippedTo(Builder $query, ?Carbon $to): Builder
    {
        return $to === null
            ? $query
            : $query->whereRaw(self::SHIPPED_AT_SQL . ' <= ?', [$to->copy()->endOfDay()]);
    }

    public function scopeOfCarrier(Builder $query, ?string $carrier): Builder
    {
        return $carrier === null
            ? $query
            : $query->whereRaw(self::CARRIER_SQL . ' = ?', [strtolower($carrier)]);
    }

    private static function onlyCancelled(Builder $order): Builder
    {
        return $order->where(
            fn (Builder $query): Builder => $query
                ->whereIn('status', [OrderStatusEnum::CANCELED->value, CancelOrderAction::CANCELLED_STATUS_SLUG])
                ->orWhereHas(
                    'orderStatus',
                    fn (Builder $status): Builder => $status->where('slug', CancelOrderAction::CANCELLED_STATUS_SLUG)
                )
        );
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
