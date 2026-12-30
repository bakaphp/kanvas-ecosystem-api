<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Details\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Kanvas\Souk\Orders\Actions\CancelOrderAction;
use Kanvas\Souk\Orders\Enums\OrderStatusEnum;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;

class GetShippingMarginReportAction
{
    public function __construct(
        protected AppInterface $app,
        protected CompanyInterface $company,
        protected ?Carbon $from = null,
        protected ?Carbon $to = null,
    ) {
    }

    public function execute(): array
    {
        return $this->query()
            ->selectRaw(
                "DATE_FORMAT(order_shipping_details.created_at, '%Y-%m') AS month,"
                . " SUBSTRING_INDEX(order_shipping_details.shipping_service, ':', 1) AS provider,"
                . ' shipping_tiers.code AS tier,'
                . ' order_shipping_details.free_shipping_rules_id AS free_shipping_rule_id,'
                . ' free_shipping_rules.name AS free_shipping_rule_name,'
                . ' order_shipping_details.currency AS currency,'
                . ' COUNT(*) AS shipments,'
                . ' SUM(order_shipping_details.customer_amount) AS customer_total,'
                . ' SUM(order_shipping_details.carrier_amount) AS carrier_total,'
                . ' SUM(order_shipping_details.customer_amount - order_shipping_details.carrier_amount) AS margin'
            )
            ->groupBy(
                'month',
                'provider',
                'tier',
                'free_shipping_rule_id',
                'free_shipping_rule_name',
                'currency',
            )
            ->orderBy('month', 'desc')
            ->orderBy('provider')
            ->orderBy('tier')
            ->get()
            ->map(fn (OrderShippingDetail $row): array => [
                'month' => $row->getAttribute('month'),
                'carrier' => $row->getAttribute('provider'),
                'tier' => $row->getAttribute('tier'),
                'free_shipping_rule_id' => $row->getAttribute('free_shipping_rule_id'),
                'free_shipping_rule_name' => $row->getAttribute('free_shipping_rule_name'),
                'currency' => $row->getAttribute('currency'),
                'shipments' => (int) $row->getAttribute('shipments'),
                'customer_total' => (float) $row->getAttribute('customer_total'),
                'carrier_total' => (float) $row->getAttribute('carrier_total'),
                'margin' => (float) $row->getAttribute('margin'),
            ])
            ->all();
    }

    private function onlyCancelled(Builder $order): Builder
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

    private function query(): Builder
    {
        return OrderShippingDetail::query()
            ->fromApp($this->app->getId())
            ->fromCompany($this->company->getId())
            ->notDeleted()
            ->whereNotNull('order_shipping_details.carrier_amount')
            ->where(
                fn (Builder $query): Builder => $query
                    ->whereNotNull('order_shipping_details.carrier_charge')
                    ->orWhereDoesntHave('order', $this->onlyCancelled(...))
            )
            ->leftJoin(
                'shipping_tiers',
                'shipping_tiers.id',
                '=',
                'order_shipping_details.shipping_tiers_id'
            )
            ->leftJoin(
                'free_shipping_rules',
                'free_shipping_rules.id',
                '=',
                'order_shipping_details.free_shipping_rules_id'
            )
            ->when(
                $this->from,
                fn (Builder $query, Carbon $from): Builder => $query
                    ->where('order_shipping_details.created_at', '>=', $from)
            )
            ->when(
                $this->to,
                fn (Builder $query, Carbon $to): Builder => $query
                    ->where('order_shipping_details.created_at', '<=', $to)
            );
    }
}
