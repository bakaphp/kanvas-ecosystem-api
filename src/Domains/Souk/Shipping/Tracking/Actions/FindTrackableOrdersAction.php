<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tracking\Actions;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Companies\Models\Companies;
use Kanvas\Souk\Orders\Enums\DeliveryOrderStatusEnum;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Booking\Contracts\ShippingCarrier;
use Kanvas\Souk\Shipping\Booking\Enums\BookingStateEnum;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;

class FindTrackableOrdersAction
{
    public const int STALE_AFTER_DAYS = 30;

    public function __construct(
        protected AppInterface $app,
        protected Companies $company,
        protected ShippingCarrier $carrier,
        protected bool $includeUnquoted = false,
    ) {
    }

    public function execute(DeliveryOrderStatusEnum $status = DeliveryOrderStatusEnum::DISPATCHED): Collection
    {
        $orderStatus = $status->forApp($this->app);

        if ($orderStatus === null) {
            return new Collection();
        }

        $quotedProvider = 'metadata->shipping->' . ShippingConditionEnum::PROVIDER->value;

        return Order::query()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->where('order_status_id', $orderStatus->getId())
            ->where(fn (Builder $query): Builder => $query
                ->where($quotedProvider, $this->carrier->provider())
                ->when($this->includeUnquoted, fn (Builder $query): Builder => $query->orWhereNull($quotedProvider)))
            ->whereNotNull('tracking_client_id')
            ->where('shipped_date', '>=', Carbon::now()->subDays(self::STALE_AFTER_DAYS))
            ->get()
            ->reject(fn (Order $order): bool => $status === DeliveryOrderStatusEnum::DISPATCHED
                && $order->get($this->carrier->bookingStateField()) === BookingStateEnum::MANUAL_REVIEW->value)
            ->values();
    }
}
