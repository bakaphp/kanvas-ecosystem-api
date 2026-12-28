<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Movipass\Actions;

use Baka\Contracts\AppInterface;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Connectors\Movipass\Enums\MovipassOrderStatusEnum;
use Kanvas\Connectors\Movipass\Events\AssistanceRequestedEvent;
use Kanvas\Connectors\Movipass\Notifications\PendingOrderAssignmentNotification;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Orders\Models\Order;

class NotifyAvailableMechanicsAction
{
    public function __construct(
        protected readonly Order $order,
        protected readonly AppInterface $app,
        protected readonly UserInterface $user,
        protected readonly array $excludeIds = [],
        protected readonly ?Collection $mechanics = null,
    ) {
    }

    public function execute(): void
    {
        $metadata = $this->order->metadata ?? [];
        $assistanceCase = $metadata['assistance_case'] ?? ($metadata['data']['assistance_case'] ?? []);

        $mechanics = $this->mechanics ?? new GetAvailableMechanicsAction($this->app, $this->excludeIds)->execute();

        if ($mechanics->isEmpty()) {
            throw new ValidationException('No available mechanics to notify for this order');
        }

        $assistanceCase['notified_mechanic_ids'] = $mechanics->pluck('id')->toArray();
        $assistanceCase['status'] = MovipassOrderStatusEnum::AWAITING_OPERATOR->slug();
        $assistanceCase['status_updated_at'] = Carbon::now()->toISOString();

        $this->order->metadata = [
            ...$metadata,
            'assistance_case' => $assistanceCase,
            'data' => [
                ...($metadata['data'] ?? []),
                'assistance_case' => $assistanceCase,
            ],
        ];
        $this->order->saveQuietly();

        $notification = new PendingOrderAssignmentNotification($this->order);

        foreach ($mechanics as $mechanic) {
            $mechanic->notify($notification);
        }

        $this->order->transitionToStatus(
            $this->user,
            MovipassOrderStatusEnum::AWAITING_OPERATOR->slug(),
        );

        AssistanceRequestedEvent::dispatch($this->order);
    }
}
