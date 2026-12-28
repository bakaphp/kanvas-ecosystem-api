<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Movipass\Actions;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Connectors\Movipass\Concerns\InteractsWithAssistanceCase;
use Kanvas\Connectors\Movipass\Enums\OrderTypeEnum;
use Kanvas\Connectors\Movipass\Enums\RoadsideAdditionalChargeStatusEnum;
use Kanvas\Connectors\Movipass\Enums\RoadsideCaseStateEnum;
use Kanvas\Connectors\Movipass\Events\RefreshActiveAssistanceEvent;
use Kanvas\Connectors\Movipass\Notifications\RoadsideAssistanceStatusNotification;
use Kanvas\Connectors\Movipass\Services\RoadsideAuditTrail;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Models\Payments;

/**
 * The charge's truth lives on its child order and that order's payments; the copy on the case is
 * what the app and the technician read. That copy sits in client-writable metadata, so every
 * charge is re-derived on every run — never only the ones the copy claims are still open. A failed
 * card fires no order event, so this runs on the parent's events as well as the child's.
 */
class RefreshRoadsideAdditionalChargesAction
{
    use InteractsWithAssistanceCase;

    public const string APPROVED_EVENT = 'additional_payment_approved';

    public function __construct(
        private readonly Order $order,
    ) {
    }

    /**
     * @return array<int, array> the charges approved by this refresh
     */
    public function execute(): array
    {
        $assistanceCase = $this->assistanceCaseFrom($this->order);
        $chargeOrders = $this->chargeOrders();
        $charges = $this->withMissingCharges(
            is_array($assistanceCase['additional_charges'] ?? null) ? $assistanceCase['additional_charges'] : [],
            $chargeOrders
        );

        if ($charges === []) {
            return [];
        }

        $caseClosed = $this->isTerminalAssistanceStatus($this->order->orderStatus?->slug);
        $approved = [];
        $changedCharges = [];
        $changed = false;

        foreach ($charges as $index => $charge) {
            $current = RoadsideAdditionalChargeStatusEnum::tryFrom((string) ($charge['status'] ?? ''));

            $chargeOrder = $chargeOrders->get((int) ($charge['order_id'] ?? 0));
            $resolved = $this->resolveStatus($chargeOrder, $caseClosed);

            if ($resolved === $current) {
                continue;
            }

            if ($resolved === RoadsideAdditionalChargeStatusEnum::CANCELLED) {
                $chargeOrder?->fulfillCancelled();
            }

            $charges[$index]['status'] = $resolved->value;
            $charges[$index]['status_updated_at'] = Carbon::now()->toISOString();
            $changed = true;
            $changedCharges[] = $charges[$index];

            if ($resolved === RoadsideAdditionalChargeStatusEnum::APPROVED) {
                $approved[] = $charges[$index];
            }
        }

        if (! $changed) {
            return [];
        }

        $assistanceCase['additional_charges'] = $charges;
        $assistanceCase['additional_payment_pending'] = $this->hasOutstandingAdditionalCharges($assistanceCase);
        $this->saveAssistanceCase($this->order, $assistanceCase);

        foreach ($changedCharges as $charge) {
            RoadsideAuditTrail::forOrder(
                order: $this->order,
                module: 'payment',
                action: 'additional_charge_' . ($charge['status'] ?? 'updated'),
                after: ['charge_id' => $charge['id'] ?? null, 'status' => $charge['status'] ?? null],
            );
        }

        $this->resumeInterruptedState($assistanceCase);

        $mechanicId = (int) ($assistanceCase['mechanic']['user_id'] ?? 0);
        RefreshActiveAssistanceEvent::dispatch($this->order, $mechanicId > 0 ? $mechanicId : (int) $this->order->users_id);

        if ($approved !== []) {
            $notification = new RoadsideAssistanceStatusNotification(
                $this->order,
                'Additional payment approved',
                'The additional charge was paid. The technician can continue the service.',
                self::APPROVED_EVENT,
            );
            $this->notifySafely($this->resolveCaseUser($mechanicId), $notification);
            $this->notifySafely($this->resolveCaseUser($this->order->users_id), $notification);
        }

        return $approved;
    }

    /**
     * @return Collection<int, Order>
     */
    private function chargeOrders(): Collection
    {
        return Order::query()
            ->where('parent_id', $this->order->getId())
            ->notDeleted()
            ->whereHas(
                'orderType',
                fn (Builder $query) => $query->where('name', OrderTypeEnum::ROADSIDE_ADDITIONAL_CHARGE->value)
            )
            ->get()
            ->keyBy('id');
    }

    /**
     * A client can drop a charge from the copy or point it at another order, which would let the case
     * close without collecting it. Its status is left out so this run resolves it.
     */
    private function withMissingCharges(array $charges, Collection $chargeOrders): array
    {
        $listedIds = array_map('intval', array_column($charges, 'order_id'));

        foreach ($chargeOrders->except($listedIds) as $chargeOrder) {
            $charges[] = [
                'id' => (string) Str::uuid(),
                'concept' => $chargeOrder->metadata['data']['roadside_additional_charge']['concept'] ?? null,
                'total' => (float) $chargeOrder->total_gross_amount,
                'order_id' => $chargeOrder->getId(),
                'order_uuid' => $chargeOrder->uuid,
                'registered_at' => $chargeOrder->created_at?->toISOString(),
            ];
        }

        return $charges;
    }

    private function resolveStatus(?Order $chargeOrder, bool $caseClosed): RoadsideAdditionalChargeStatusEnum
    {
        if ($chargeOrder?->payment_status === PaymentStatusEnum::PAID->value) {
            return RoadsideAdditionalChargeStatusEnum::APPROVED;
        }

        // Paid wins over closed: money that already moved has to show as collected, and a charge
        // nobody can pay any more must stop blocking anything.
        if ($caseClosed || $chargeOrder === null) {
            return RoadsideAdditionalChargeStatusEnum::CANCELLED;
        }

        $latestPayment = Payments::getLatestForEntity(
            $chargeOrder,
            array_column(PaymentStatusEnum::cases(), 'value'),
        );

        return $latestPayment?->status === PaymentStatusEnum::FAILED->value
            ? RoadsideAdditionalChargeStatusEnum::REJECTED
            : RoadsideAdditionalChargeStatusEnum::PENDING;
    }

    /**
     * Once nothing is owed the case goes back to the stage the charge interrupted.
     */
    private function resumeInterruptedState(array $assistanceCase): void
    {
        $interrupted = RoadsideCaseStateEnum::tryFrom((string) ($assistanceCase['interrupted_state'] ?? ''));

        if ($interrupted === null
            || ($assistanceCase['state'] ?? null) !== RoadsideCaseStateEnum::ADDITIONAL_PAYMENT_PENDING->value
            || $this->hasOutstandingAdditionalCharges($assistanceCase)
        ) {
            return;
        }

        try {
            new TransitionRoadsideCaseStateAction($this->order, $interrupted, reason: 'additional charges settled')
                ->execute();
        } catch (ValidationException) {
        }
    }
}
