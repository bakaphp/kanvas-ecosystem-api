<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Movipass\Actions;

use Kanvas\Connectors\Movipass\Enums\OrderTypeEnum;
use Kanvas\Souk\Orders\Actions\AssignCorporateOrderOwnerAction;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Models\Payments;
use Kanvas\Users\Models\Users;

class AssignImpoundOrderToPayerAction
{
    private ?Payments $payment = null;

    public function __construct(
        private readonly Order $order,
    ) {
    }

    public function payer(): ?Users
    {
        if ($this->order->orderType?->name !== OrderTypeEnum::IMPOUND_LOT->value) {
            return null;
        }

        $this->payment ??= Payments::getLatestForEntity($this->order, [PaymentStatusEnum::PAID->value]);

        return $this->payment?->user;
    }

    public function needsMove(): bool
    {
        $payer = $this->payer();

        if ($payer === null) {
            return false;
        }

        $customer = new AssignCorporateOrderOwnerAction($this->order, $payer)->existingCustomer($payer);

        return $customer === null || $customer->getId() !== (int) $this->order->people_id;
    }

    public function execute(): ?array
    {
        $payer = $this->payer();

        if ($payer === null) {
            return null;
        }

        $customer = new AssignCorporateOrderOwnerAction($this->order, $payer)->resolveCustomer($payer);

        if ($customer === null || $customer->getId() === (int) $this->order->people_id) {
            return null;
        }

        $changes = [
            'payment_id' => $this->payment->getId(),
            'previous_people_id' => (int) $this->order->people_id,
            'new_people_id' => $customer->getId(),
        ];

        $this->order->people_id = $customer->getId();
        $this->order->saveQuietly();
        $this->order->searchable();

        activity()
            ->causedBy($payer)
            ->performedOn($this->order)
            ->withProperties($changes)
            ->log('IMPOUND_ORDER_ASSIGNED_TO_PAYER');

        return $changes;
    }
}
