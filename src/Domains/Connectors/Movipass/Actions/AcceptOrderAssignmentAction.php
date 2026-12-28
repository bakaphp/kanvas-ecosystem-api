<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Movipass\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Connectors\Movipass\Concerns\InteractsWithAssistanceCase;
use Kanvas\Connectors\Movipass\Enums\MovipassOrderStatusEnum;
use Kanvas\Connectors\Movipass\Events\AssistanceAssignedEvent;
use Kanvas\Connectors\Movipass\Notifications\RoadsideAssistanceStatusNotification;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Users\Models\Users;

class AcceptOrderAssignmentAction
{
    use InteractsWithAssistanceCase;

    public function __construct(
        protected readonly Order $order,
        protected readonly Users $mechanic,
    ) {
    }

    public function execute(): Order
    {
        $order = DB::connection('commerce')->transaction(function () {
            $order = Order::where('id', $this->order->getId())
                ->lockForUpdate()
                ->firstOrFail();

            if ($order->orderStatus?->slug !== MovipassOrderStatusEnum::AWAITING_OPERATOR->slug()) {
                throw new ValidationException('Order is no longer available for assignment');
            }

            $assistanceCase = $this->assistanceCaseFrom($order);

            if (! $this->wasNotified($assistanceCase, $this->mechanic->getId())) {
                throw new ValidationException('Mechanic was not notified of this order');
            }

            $existingMechanicData = is_array($assistanceCase['mechanic'] ?? null) ? $assistanceCase['mechanic'] : [];
            $mechanicBlock = $this->buildMechanicBlock($this->mechanic, $existingMechanicData);
            $assistanceCase['mechanic'] = $mechanicBlock;
            $assistanceCase['status'] = MovipassOrderStatusEnum::PROVIDER_ASSIGNED->slug();
            $assistanceCase['status_updated_at'] = Carbon::now()->toISOString();

            $this->saveAssistanceCase($order, $assistanceCase);

            $this->transitionOrFail($order, $this->mechanic, MovipassOrderStatusEnum::PROVIDER_ASSIGNED);
            new GenerateRoadsideAssistancePinAction($order)->execute();

            $order->refresh();
            $this->transitionOrFail($order, $this->mechanic, MovipassOrderStatusEnum::DISPATCHED);

            return $order;
        });

        AssistanceAssignedEvent::dispatch($order, $this->mechanic);

        $this->notifySafely($this->mechanic, new RoadsideAssistanceStatusNotification(
            $order,
            'Order assigned',
            'You have been assigned to a roadside assistance order.',
            MovipassOrderStatusEnum::DISPATCHED->slug(),
        ));

        $this->notifySafely($order->user, new RoadsideAssistanceStatusNotification(
            $order,
            'Mechanic assigned',
            'A mechanic has been assigned to your order and is on the way.',
            MovipassOrderStatusEnum::DISPATCHED->slug(),
        ));

        return $order;
    }
}
