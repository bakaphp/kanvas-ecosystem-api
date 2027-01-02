<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Actions;

use Kanvas\Insurance\DataTransferObject\VerifiedInsuranceOrder;
use Kanvas\Souk\Orders\Models\Order;

class PriceInsuranceOrderAction
{
    public function __construct(
        private readonly Order $order,
        private readonly VerifiedInsuranceOrder $verified,
    ) {
    }

    public function execute(): void
    {
        $item = $this->verified->planItem;

        if ((float) $item->unit_price_gross_amount > 0) {
            return;
        }

        $item->unit_price_gross_amount = $this->verified->planPrice;
        $item->unit_price_net_amount = $this->verified->planPrice;
        $item->saveOrFail();

        $this->order->calculateTotal(autoSave: false)->saveQuietly();
    }
}
