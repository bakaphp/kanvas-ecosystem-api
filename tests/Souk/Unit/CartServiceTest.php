<?php

declare(strict_types=1);

namespace Tests\Souk\Unit;

use Kanvas\Souk\Cart\Services\CartService;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Wearepixel\Cart\Cart;
use Wearepixel\Cart\CartCollection;
use Wearepixel\Cart\ItemCollection;

final class CartServiceTest extends TestCase
{
    #[DataProvider('totalProvider')]
    public function testTheTotalIsInTheMinorUnitOfItsCurrency(string $currency, float $total, int $expected): void
    {
        $item = new ItemCollection(['attributes' => ['currency' => ['code' => $currency]]], []);
        $cart = Mockery::mock(Cart::class);
        $cart->shouldReceive('getTotal')->andReturn($total);
        $cart->shouldReceive('getContent')->andReturn(new CartCollection([$item]));

        $this->assertSame($expected, new CartService($cart)->totalInMinorUnits());
    }

    public static function totalProvider(): array
    {
        return [
            'dollars' => ['USD', 19.99, 1999],
            'yen' => ['JPY', 1000.0, 1000],
        ];
    }
}
