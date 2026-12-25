<?php

declare(strict_types=1);

namespace Tests\Souk\Concerns;

use Illuminate\Events\Dispatcher;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\Variants\Models\Variants;
use Wearepixel\Cart\Cart;

trait BuildsShippingCart
{
    protected function shippingCart(array $lines): Cart
    {
        $key = uniqid('shipping-cart-');
        $cart = new Cart(
            new Store($key, new ArraySessionHandler(120)),
            new Dispatcher(),
            $key,
            $key,
            ['driver' => 'session', 'format_numbers' => false, 'decimals' => 2, 'round_mode' => 'down'],
        );

        foreach ($lines as [$variantId, $price, $quantity]) {
            $cart->add($variantId, "Variant {$variantId}", $price, $quantity);
        }

        return $cart;
    }

    protected function variantOfProduct(?string $eligibleValue, float $weight = 1.0): Variants
    {
        $attributes = $eligibleValue === null ? [] : [['name' => 'Free Shipping Eligible', 'value' => $eligibleValue]];
        $data = $this->graphQLData($this->createProduct([
            'name' => 'Product ' . uniqid(),
            'description' => 'Eligibility product',
            'sku' => uniqid('sku-'),
            'slug' => uniqid('eligibility-'),
            'weight' => $weight,
            'attributes' => $attributes,
        ]), 'createProduct');

        $variant = Products::findOrFail($data['id'])->variants()->firstOrFail();
        $variant->weight = $weight;
        $variant->saveQuietly();

        return $variant;
    }

    protected function categorize(Variants $variant): int
    {
        $response = $this->graphQL('
            mutation($data: CategoryInput!) {
                createCategory(input: $data) { id }
            }', ['data' => [
            'name' => 'Category ' . uniqid(),
            'code' => uniqid('cat-'),
            'position' => 1,
            'is_published' => true,
            'weight' => 0,
        ]]);
        $categoryId = (int) $this->graphQLData($response, 'createCategory')['id'];

        Products::findOrFail($variant->products_id)->categories()->attach($categoryId);

        return $categoryId;
    }

    protected function tag(Variants $variant): int
    {
        $product = Products::findOrFail($variant->products_id);
        $product->addTag('collection-' . uniqid());

        return (int) $product->tags()->firstOrFail()->getId();
    }
}
