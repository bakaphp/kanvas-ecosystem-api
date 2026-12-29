<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Details\Actions;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Collection;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Throwable;

class BackfillOrderShippingDetailsAction
{
    public function __construct(protected AppInterface $app, protected int $chunkSize = 500)
    {
    }

    public function execute(): int
    {
        $recorded = 0;

        Order::query()
            ->fromApp($this->app->getId())
            ->notDeleted()
            ->whereNotNull('metadata')
            ->where('metadata', 'like', '%"' . ShippingConditionEnum::PROVIDER->value . '"%')
            ->doesntHave('shippingDetails')
            ->chunkById($this->chunkSize, function (Collection $orders) use (&$recorded): void {
                foreach ($orders as $order) {
                    $recorded += (int) $this->record($order);
                }
            });

        return $recorded;
    }

    private function record(Order $order): bool
    {
        if (! isset($order->metadata['shipping'][ShippingConditionEnum::QUOTED_AT->value])) {
            return false;
        }

        try {
            return RecordOrderShippingDetailsAction::fromOrder($order)->execute() !== null;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }
}
