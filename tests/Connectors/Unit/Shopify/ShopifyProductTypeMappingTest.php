<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\Shopify;

use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Shopify\Services\ShopifyProductService;
use Kanvas\Inventory\Channels\Models\Channels;
use Kanvas\Inventory\Warehouses\Models\Warehouses;
use Kanvas\Regions\Models\Regions;
use Tests\TestCase;

final class ShopifyProductTypeMappingTest extends TestCase
{
    public function testABlankShopifyProductTypeImportsAsDefault(): void
    {
        $this->assertSame('Default', $this->mappedProductType(''));
        $this->assertSame('Default', $this->mappedProductType('   '));
        $this->assertSame('Default', $this->mappedProductType(null));
    }

    public function testANamedShopifyProductTypeIsKept(): void
    {
        $this->assertSame('Snowboard', $this->mappedProductType('Snowboard'));
    }

    private function mappedProductType(?string $productType): string
    {
        $region = new Regions();
        $region->id = 1;
        $warehouse = new Warehouses();
        $warehouse->id = 1;
        $warehouse->name = 'Default';
        $channel = new Channels();
        $channel->name = 'Default';

        $service = new ShopifyProductService(
            app: app(Apps::class),
            company: static::$cachedUser->getCurrentCompany(),
            region: $region,
            productId: 1001,
            user: static::$cachedUser,
            warehouses: $warehouse,
            channel: $channel,
        );

        return $service->mapProductForImport([
            'id' => 1001,
            'title' => 'Board',
            'body_html' => null,
            'handle' => 'board',
            'images' => [],
            'tags' => '',
            'product_type' => $productType,
            'category' => null,
            'status' => 'active',
            'vendor' => 'Acme',
            'options' => [['name' => 'Title', 'values' => ['Default Title']]],
            'variants' => [[
                'id' => 2001,
                'title' => 'Default Title',
                'sku' => 'BOARD-1',
                'price' => '10.00',
                'compare_at_price' => null,
                'barcode' => null,
                'inventory_item_id' => 3001,
                'inventory_quantity' => 1,
                'option1' => 'Default Title',
            ]],
        ])['productType']['name'];
    }
}
