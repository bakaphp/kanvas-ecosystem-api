<?php

declare(strict_types=1);

namespace Tests\Souk\Cart;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Redis;
use Kanvas\Apps\Models\Apps;
use Kanvas\Souk\Cart\Models\Cart as CartModel;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Tests\TestCase;
use Wearepixel\Cart\Cart;
use Wearepixel\Cart\CartCondition;

final class RedisCartDriverTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'commerce'];

    private string $sessionId;

    /** @var list<string> */
    private array $redisKeys = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->sessionId = uniqid('cart-driver-');
    }

    protected function tearDown(): void
    {
        foreach ($this->redisKeys as $key) {
            Redis::connection('cart')->del($key);
        }

        parent::tearDown();
    }

    public function testACartIsReadBackWithTheRawSessionKeyAndAnExpiry(): void
    {
        $this->addItem($this->cart());

        $cart = $this->cart();

        $this->assertSame($this->sessionId, $cart->getSessionKey());
        $this->assertSame(200.5, $cart->getTotal());
        $this->assertEqualsWithDelta(
            60 * 60 * 24 * 30,
            Redis::connection('cart')->ttl($this->storageKey()),
            60
        );
    }

    public function testACartStoredByTheOldPackageStillLoads(): void
    {
        Redis::connection('cart')->set($this->storageKey(), json_encode([
            'session_id' => $this->sessionId,
            'items' => [
                '7' => [
                    'id' => 7,
                    'name' => 'Old item',
                    'price' => 50,
                    'quantity' => 2,
                    'attributes' => ['currency' => ['code' => 'USD']],
                    'conditions' => [],
                ],
            ],
            'conditions' => [
                'SAVE10' => [
                    'name' => 'SAVE10',
                    'type' => 'discount',
                    'target' => 'subtotal',
                    'value' => '-10%',
                    'order' => 1,
                    'attributes' => [],
                ],
            ],
        ]));

        $cart = $this->cart();

        $this->assertSame('USD', $cart->get(7)['attributes']['currency']['code']);
        $this->assertSame(90.0, $cart->getTotal());
    }

    public function testTheSameSessionIsADifferentCartInAnotherApp(): void
    {
        $app = app(Apps::class);
        $otherApp = new Apps()->forceFill(['id' => $app->getId() + 900000]);
        $this->redisKeys[] = $this->storageKey($otherApp);
        $this->app['auth']->forgetGuards();
        $this->addItem($this->cart());

        try {
            $this->app->instance(Apps::class, $otherApp);
            $this->assertTrue($this->cart()->isEmpty());
        } finally {
            $this->app->instance(Apps::class, $app);
        }

        $this->assertFalse($this->cart()->isEmpty());
    }

    public function testACartLostFromRedisIsRestoredFromTheDatabase(): void
    {
        $cart = $this->cart();
        $this->addItem($cart);
        $cart->condition($this->coupon());
        Redis::connection('cart')->del($this->storageKey());

        $restored = $this->cart();

        $this->assertCount(1, $restored->getContent());
        $this->assertSame(180.45, $restored->getTotal());
    }

    public function testAClearedCartIsNotRestored(): void
    {
        $cart = $this->cart();
        $this->addItem($cart);
        $cart->clear();

        $this->assertTrue($this->cart()->isEmpty());
    }

    public function testTheCartIsMirroredToTheDatabase(): void
    {
        $this->addItem($this->cart());

        $row = CartModel::where('session_id', $this->storageKey())->firstOrFail();

        $this->assertEquals(200.5, $row->amount);
        $this->assertSame('dop', $row->currency);
        $this->assertSame('pending', $row->status);
        $this->assertEquals(auth()->user()->getId(), $row->users_id);
        $this->assertCount(1, $row->items);
    }

    public function testGoingBackToAnEarlierSessionDropsTheCartUsedLast(): void
    {
        $this->addItem($this->cart());
        $earlierSession = $this->sessionId;
        $earlierKey = $this->storageKey();

        $this->travel(1)->minutes();
        $this->sessionId = uniqid('cart-driver-');
        $this->addItem($this->cart());
        $latestKey = $this->storageKey();

        $this->sessionId = $earlierSession;
        $this->cart();

        $this->assertNull(CartModel::where('session_id', $latestKey)->first());
        $this->assertNotNull(CartModel::where('session_id', $earlierKey)->first());
    }

    public function testRenamingTheSessionMovesTheCart(): void
    {
        $cart = $this->cart();
        $this->addItem($cart);
        $oldKey = $this->storageKey();
        $this->sessionId = uniqid('cart-driver-');
        $cart->setSessionKey($this->sessionId);

        $this->assertNull(CartModel::where('session_id', $oldKey)->first());
        $this->assertEquals(0, Redis::connection('cart')->exists($oldKey));
        $this->assertCount(1, $this->cart()->getContent());
    }

    public function testTheReportedDiscountMatchesWhatIsTakenOffWhenShippingCameFirst(): void
    {
        $cart = $this->cart();
        $cart->add(1, 'Item', 100.0, 1);
        $cart->condition(new CartCondition([
            'name' => ShippingConditionEnum::NAME->value,
            'type' => ShippingConditionEnum::TYPE->value,
            'target' => ShippingConditionEnum::TARGET->value,
            'value' => '+20',
        ]));
        $cart->condition($this->coupon());

        $this->assertSame(108.0, $cart->getTotal());
        $this->assertSame(12.0, $cart->getCalculatedValueForCondition('SAVE10'));
    }

    private function cart(): Cart
    {
        $this->redisKeys[] = $this->storageKey();

        return app('cart')->session($this->sessionId);
    }

    private function storageKey(?Apps $app = null): string
    {
        return 'kanvas_souk_cart_' . ($app ?? app(Apps::class))->getId() . '_' . $this->sessionId;
    }

    private function addItem(Cart $cart): void
    {
        $cart->add([
            'id' => 1,
            'name' => 'Item',
            'price' => 100.25,
            'quantity' => 2,
            'attributes' => ['currency' => ['code' => 'DOP']],
        ]);
    }

    private function coupon(): CartCondition
    {
        return new CartCondition([
            'name' => 'SAVE10',
            'type' => 'discount',
            'target' => 'subtotal',
            'value' => '-10%',
            'order' => 1,
        ]);
    }
}
