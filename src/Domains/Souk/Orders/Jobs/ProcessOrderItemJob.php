<?php

declare(strict_types=1);

namespace Kanvas\Souk\Orders\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Souk\Cart\Actions\AddToCartAction;
use Kanvas\Souk\Orders\Services\OrderItemService;
use Kanvas\Users\Models\Users;

class ProcessOrderItemJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;
    use KanvasJobsTrait;

    public function __construct(
        public Apps $app,
        public Users $user,
        public Companies $currentUserCompany,
        public array $orderItems,
        public int $channelId,
        public string $sessionId,
    ) {
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);
        $cart = app('cart')->session($this->sessionId);

        $orderItemService = new OrderItemService($this->app, $this->user, $this->currentUserCompany);
        $result = $orderItemService->processOrderItems($this->orderItems, $this->channelId);

        // Nobody is waiting on the response here, so the lines that pass go to the cart and the rest are logged
        // instead of rejecting the whole file like the synchronous path does.
        if ($result['errors'] !== []) {
            Log::info('Queued order import skipped lines', [
                'apps_id' => $this->app->getId(),
                'users_id' => $this->user->getId(),
                'errors' => $result['errors'],
            ]);
        }

        if ($result['validItems'] === []) {
            return;
        }

        new AddToCartAction($this->app, $this->currentUserCompany, $this->user)
            ->execute($cart, $result['validItems']);
    }
}
