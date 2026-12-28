<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Movipass\Actions;

use Baka\Support\Geo;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Support\Carbon;
use Kanvas\Connectors\Movipass\Concerns\InteractsWithAssistanceCase;
use Kanvas\Connectors\Movipass\Enums\CustomFieldEnum;
use Kanvas\Connectors\Movipass\Enums\MovipassOrderStatusEnum;
use Kanvas\Connectors\Movipass\Events\AssistanceAssignedEvent;
use Kanvas\Connectors\Movipass\Notifications\RoadsideAssistanceStatusNotification;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Users\Models\Users;

class AssignMechanicToOrderAction
{
    use InteractsWithAssistanceCase;

    public function __construct(
        protected readonly Order $order,
        protected readonly UserInterface $user,
        protected readonly ?Users $mechanic = null,
    ) {
    }

    public function execute(): Users
    {
        $assistanceCase = $this->assistanceCaseFrom($this->order);

        if ($this->mechanic !== null) {
            $mechanic = $this->mechanic;
        } else {
            $mechanics = new GetAvailableMechanicsAction($this->order->app)->execute();

            if ($mechanics->isEmpty()) {
                throw new ValidationException('No available mechanics for this order');
            }

            $mechanic = $this->selectBestMechanic($mechanics, $assistanceCase);
        }

        $existingMechanicData = is_array($assistanceCase['mechanic'] ?? null) ? $assistanceCase['mechanic'] : [];
        $mechanicBlock = $this->buildMechanicBlock($mechanic, $existingMechanicData);

        $assistanceCase['mechanic'] = $mechanicBlock;
        $assistanceCase['status'] = MovipassOrderStatusEnum::PROVIDER_ASSIGNED->slug();
        $assistanceCase['status_updated_at'] = Carbon::now()->toISOString();
        unset(
            $assistanceCase['assign_mechanic_id'],
            $assistanceCase['mechanic_completion_requested'],
            $assistanceCase['mechanic_completion_resolved'],
            $assistanceCase['mechanic_completion_requested_at'],
            $assistanceCase['pending_user_confirmation'],
        );

        $this->saveAssistanceCase($this->order, $assistanceCase);
        $this->order->set(CustomFieldEnum::ORDER_MECHANIC_USERS_ID->value, $mechanic->getId());

        $this->transitionOrFail($this->order, $this->user, MovipassOrderStatusEnum::PROVIDER_ASSIGNED);
        new GenerateRoadsideAssistancePinAction($this->order)->execute();
        $this->order->refresh();
        $this->transitionOrFail($this->order, $this->user, MovipassOrderStatusEnum::DISPATCHED);

        AssistanceAssignedEvent::dispatch($this->order, $mechanic);

        $this->notifySafely($mechanic, new RoadsideAssistanceStatusNotification(
            $this->order,
            'Order assigned',
            'You have been assigned to a roadside assistance order.',
            MovipassOrderStatusEnum::DISPATCHED->slug(),
        ));

        $this->notifySafely($this->order->user, new RoadsideAssistanceStatusNotification(
            $this->order,
            'Mechanic assigned',
            'A mechanic has been assigned to your order and is on the way.',
            MovipassOrderStatusEnum::DISPATCHED->slug(),
        ));

        return $mechanic;
    }

    protected function selectBestMechanic($mechanics, array $assistanceCase): Users
    {
        $orderLocation = is_array($assistanceCase['location'] ?? null) ? $assistanceCase['location'] : null;

        if ($orderLocation === null || ! isset($orderLocation['lat'], $orderLocation['lng'])) {
            return $mechanics->first();
        }

        return $mechanics
            ->sortBy(function (Users $mechanic) use ($orderLocation) {
                $lat = $mechanic->get(CustomFieldEnum::MECHANIC_LAT->value);
                $lng = $mechanic->get(CustomFieldEnum::MECHANIC_LNG->value);

                if ($lat === null || $lng === null) {
                    return PHP_INT_MAX;
                }

                return Geo::distanceKm(
                    (float) $orderLocation['lat'],
                    (float) $orderLocation['lng'],
                    (float) $lat,
                    (float) $lng,
                );
            })
            ->first();
    }
}
