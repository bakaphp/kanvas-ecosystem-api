<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Details\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Support\Carbon;
use Kanvas\Souk\Orders\Enums\DateGroupByEnum;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use stdClass;

class GetCarrierPayablesAction
{
    public function __construct(
        protected AppInterface $app,
        protected CompanyInterface $company,
        protected DateGroupByEnum $groupBy = DateGroupByEnum::MONTH,
        protected ?Carbon $from = null,
        protected ?Carbon $to = null,
    ) {
    }

    public function execute(): array
    {
        $customerAmount = OrderShippingDetail::customerAmountSql();

        return OrderShippingDetail::query()
            ->fromApp($this->app->getId())
            ->fromCompany($this->company->getId())
            ->notDeleted()
            ->shipped()
            ->owedToCarrier()
            ->shippedFrom($this->from)
            ->shippedTo($this->to)
            ->selectRaw(
                $this->groupBy->periodStartSql(OrderShippingDetail::SHIPPED_AT_SQL) . ' AS period_start,'
                . ' ' . OrderShippingDetail::CARRIER_SQL . ' AS carrier,'
                . ' currency,'
                . ' COUNT(*) AS shipments,'
                . ' COUNT(carrier_charge) AS billed_shipments,'
                . ' SUM(COALESCE(carrier_charge, carrier_amount) IS NULL) AS unknown_cost_shipments,'
                . " SUM({$customerAmount}) AS customer_total,"
                . ' COALESCE(SUM(carrier_amount), 0) AS quoted_total,'
                . ' COALESCE(SUM(carrier_charge), 0) AS billed_total,'
                . ' COALESCE(SUM(carrier_charge - carrier_amount), 0) AS billing_difference,'
                . ' COALESCE(SUM(COALESCE(carrier_charge, carrier_amount)), 0) AS payable_total,'
                . " COALESCE(SUM({$customerAmount} - COALESCE(carrier_charge, carrier_amount)), 0) AS margin"
            )
            ->groupBy('period_start', 'carrier', 'currency')
            ->orderBy('period_start', 'desc')
            ->orderBy('carrier')
            ->orderBy('currency')
            ->toBase()
            ->get()
            ->map(fn (stdClass $row): array => [
                'period_start' => $row->period_start,
                'carrier' => $row->carrier,
                'currency' => $row->currency,
                'shipments' => (int) $row->shipments,
                'billed_shipments' => (int) $row->billed_shipments,
                'unknown_cost_shipments' => (int) $row->unknown_cost_shipments,
                'customer_total' => (float) $row->customer_total,
                'quoted_total' => (float) $row->quoted_total,
                'billed_total' => (float) $row->billed_total,
                'billing_difference' => (float) $row->billing_difference,
                'payable_total' => (float) $row->payable_total,
                'margin' => (float) $row->margin,
            ])
            ->all();
    }
}
