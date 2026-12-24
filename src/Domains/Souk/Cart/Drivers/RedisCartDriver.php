<?php

declare(strict_types=1);

namespace Kanvas\Souk\Cart\Drivers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Souk\Cart\Models\Cart;
use Override;
use Wearepixel\Cart\Drivers\Contracts\CartDriver;

class RedisCartDriver implements CartDriver
{
    private const string KEY_PREFIX = 'kanvas_souk_cart_';
    private const int TTL_SECONDS = 60 * 60 * 24 * 30;

    private array $items = [];
    private array $conditions = [];
    private ?Cart $cartModel = null;

    public function __construct(
        private string $sessionKey,
        private readonly Apps $app,
        private readonly ?Authenticatable $user = null,
        private readonly bool $syncToDatabase = true,
    ) {
        $this->load();
    }

    #[Override]
    public function getSessionKey(): string
    {
        return $this->sessionKey;
    }

    #[Override]
    public function setSessionKey(string $sessionKey): void
    {
        Redis::connection('cart')->del($this->storageKey());

        $this->sessionKey = $sessionKey;
        $this->cartModel?->update(['session_id' => $this->storageKey()]);
        $this->save();
    }

    #[Override]
    public function getDriverName(): string
    {
        return 'redis';
    }

    #[Override]
    public function getItems(): array
    {
        return $this->items;
    }

    #[Override]
    public function putItems(array $items): void
    {
        $this->items = $items;
        $this->save();
    }

    #[Override]
    public function getConditions(): array
    {
        return $this->conditions;
    }

    #[Override]
    public function putConditions(array $conditions): void
    {
        $this->conditions = $conditions;
        $this->save();
    }

    #[Override]
    public function clearItems(): void
    {
        $this->putItems([]);
    }

    #[Override]
    public function flush(): void
    {
        Redis::connection('cart')->del($this->storageKey());
        $this->cartModel?->delete();

        $this->items = [];
        $this->conditions = [];
    }

    #[Override]
    public function getSessionModel(): ?Cart
    {
        return $this->cartModel;
    }

    /**
     * The app id keeps two tenants that send the same shopper identifier on separate carts.
     */
    private function storageKey(): string
    {
        return self::KEY_PREFIX . $this->app->getId() . '_' . $this->sessionKey;
    }

    private function load(): void
    {
        $stored = Redis::connection('cart')->get($this->storageKey());

        if ($stored) {
            $data = json_decode($stored, true);
            $this->items = $data['items'] ?? [];
            $this->conditions = $data['conditions'] ?? [];

            if ($this->syncToDatabase) {
                $this->cartModel = $this->currentUserCart() ?? $this->firstOrCreateCart();
            }

            return;
        }

        if (! $this->syncToDatabase) {
            return;
        }

        $this->cartModel = Cart::query()
            ->fromApp($this->app)
            ->where('session_id', $this->storageKey())
            ->first();

        if ($this->cartModel === null) {
            $this->cartModel = $this->firstOrCreateCart();

            return;
        }

        $this->items = $this->cartModel->items ?? [];
        $this->conditions = $this->cartModel->conditions ?? [];
        $this->saveToRedis();
    }

    /**
     * A signed-in shopper keeps one open cart per app: one left under another session is dropped.
     */
    private function currentUserCart(): ?Cart
    {
        if ($this->user === null) {
            return null;
        }

        $cart = Cart::query()
            ->fromApp($this->app)
            ->where('users_id', $this->user->getAuthIdentifier())
            ->whereIn('status', ['pending', 'abandoned'])
            ->orderByDesc('updated_at')
            ->first();

        if ($cart === null) {
            return null;
        }

        if ($cart->session_id !== $this->storageKey()) {
            $cart->delete();

            return null;
        }

        $cart->update([
            ...$this->ownerAttributes(),
            ...$this->contentAttributes(),
            'updated_at' => now(),
        ]);

        return $cart;
    }

    private function firstOrCreateCart(): Cart
    {
        return Cart::firstOrCreate(
            [
                'session_id' => $this->storageKey(),
                'apps_id' => $this->app->getId(),
            ],
            [
                ...$this->ownerAttributes(),
                ...$this->contentAttributes(),
                'status' => 'pending',
            ],
        );
    }

    private function save(): void
    {
        $this->saveToRedis();
        $this->cartModel?->update($this->contentAttributes());
    }

    private function saveToRedis(): void
    {
        Redis::connection('cart')->setex(
            $this->storageKey(),
            self::TTL_SECONDS,
            json_encode([
                'session_id' => $this->sessionKey,
                'items' => $this->items,
                'conditions' => $this->conditions,
            ])
        );
    }

    private function ownerAttributes(): array
    {
        return [
            'companies_id' => $this->user !== null ? LocationContext::shoppingCompany($this->user)->getId() : 0,
            'users_id' => $this->user?->getAuthIdentifier(),
            'email' => $this->user?->email,
        ];
    }

    private function contentAttributes(): array
    {
        return [
            'amount' => array_sum(array_map(
                fn (array $item): float => (float) ($item['price'] ?? 0) * (float) ($item['quantity'] ?? 1),
                $this->items,
            )),
            'currency' => $this->currency(),
            'items' => $this->items,
            'conditions' => $this->conditions,
            'metadata' => ['last_updated' => Carbon::now()->toISOString()],
        ];
    }

    private function currency(): string
    {
        foreach ($this->items as $item) {
            $code = $item['attributes']['currency']['code'] ?? null;

            if (! empty($code)) {
                return strtolower($code);
            }
        }

        return 'usd';
    }
}
