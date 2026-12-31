<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Details\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use stdClass;

class GetPendingCarrierShipmentsAction
{
    public function __construct(
        protected AppInterface $app,
        protected CompanyInterface $company,
    ) {
    }

    public function execute(): array
    {
        return OrderShippingDetail::query()
            ->fromApp($this->app->getId())
            ->fromCompany($this->company->getId())
            ->notDeleted()
            ->notShipped()
            ->owedToCarrier()
            ->selectRaw(
                OrderShippingDetail::CARRIER_SQL . ' AS carrier,'
                . ' currency,'
                . ' COUNT(*) AS shipments,'
                . ' COALESCE(SUM(carrier_amount), 0) AS quoted_total'
            )
            ->groupBy('carrier', 'currency')
            ->orderBy('carrier')
            ->orderBy('currency')
            ->toBase()
            ->get()
            ->map(fn (stdClass $row): array => [
                'carrier' => $row->carrier,
                'currency' => $row->currency,
                'shipments' => (int) $row->shipments,
                'quoted_total' => (float) $row->quoted_total,
            ])
            ->all();
    }
}
