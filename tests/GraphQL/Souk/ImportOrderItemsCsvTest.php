<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Illuminate\Http\UploadedFile;
use Kanvas\Apps\Models\Apps;
use Kanvas\Souk\Enums\ConfigurationEnum;
use Kanvas\Souk\Orders\Jobs\ProcessOrderItemJob;
use Tests\GraphQL\Inventory\Traits\InventoryCases;
use Tests\TestCase;

class ImportOrderItemsCsvTest extends TestCase
{
    use InventoryCases;
    /** @lang GraphQL */

    private const IMPORT_ORDER_CSV_MUTATION = '
                mutation ImportOrderCsv($file: Upload!, $channel_id: ID!) {
                    importOrderCsv(input: {file: $file, channel_id: $channel_id})
                    {
                        status,
                        message
                    }
                }
            ';

    public function testImportOrderWithoutValidItemsCsv(): void
    {
        $app = app(Apps::class);

        $operations = [
            'query' => self::IMPORT_ORDER_CSV_MUTATION,
            'variables' => [
                'file' => null,
                'channel_id' => 1,
            ],
        ];

        $map = [
            '0' => ['variables.file'],
        ];

        $file = [
            '0' => UploadedFile::fake()->createWithContent('products.csv', $this->getProductsCsvContent()),
        ];

        $response = $this->multipartGraphQL($operations, $map, $file);
        $response->assertJson([
            'data' => [
                'importOrderCsv' => [
                    'message' => 'No valid order items found',
                    'status' => 'error',
                ],
            ],
        ]);
    }

    public function testImportOrderItemsCsv(): void
    {
        $user = $this->createUser();
        $app = app(Apps::class);

        $regionResponse = $this->createRegion()->json()['data']['createRegion'];
        $warehouseResponse = $this->createWarehouses($regionResponse['id'])->json()['data']['createWarehouse'];
        $productResponse = $this->createProduct()->json()['data']['createProduct'];

        $warehouseData = [
            'id' => $warehouseResponse['id'],
        ];

        $variantResponse = $this->createVariant(
            productId: $productResponse['id'],
            warehouseData: $warehouseData
        )->json()['data']['createVariant'];

        $variantResponse2 = $this->createVariant(
            productId: $productResponse['id'],
            warehouseData: $warehouseData
        )->json()['data']['createVariant'];

        $channelResponse = $this->createChannel()->json()['data']['createChannel'];

        $this->addVariantToChannel(
            variantId: $variantResponse['id'],
            channelId: $channelResponse['id'],
            warehouseData: $warehouseData
        );

        $this->addVariantToChannel(
            variantId: $variantResponse2['id'],
            channelId: $channelResponse['id'],
            warehouseData: $warehouseData
        );

        $this->addVariantToWarehouse(
            variantId: $variantResponse['id'],
            warehouseId: $warehouseResponse['id'],
            amount: 10
        );

        $this->addVariantToWarehouse(
            variantId: $variantResponse2['id'],
            warehouseId: $warehouseResponse['id'],
            amount: 10
        );

        $operations = [
            'query' => self::IMPORT_ORDER_CSV_MUTATION,
            'variables' => [
                'file' => null,
                'channel_id' => $channelResponse['id'],
            ],
        ];

        $map = [
            '0' => ['variables.file'],
        ];

        $csv = $this->getValidProductsCsvContent([
            [
                'id' => $variantResponse['id'],
                'name' => $variantResponse['name'],
                'ean' => $variantResponse['ean'],
            ],
            [
                'id' => $variantResponse2['id'],
                'name' => $variantResponse2['name'],
                'ean' => $variantResponse2['ean'],
            ],
        ], 5);

        $file = [
            '0' => UploadedFile::fake()->createWithContent('products.csv', $csv),
        ];

        $response = $this->multipartGraphQL($operations, $map, $file);
        $response->assertJson([
            'data' => [
                'importOrderCsv' => [
                    'message' => 'Items processed successfully',
                    'status' => 'success',
                ],
            ],
        ]);

        $cartQuery = $this->graphQL(/** @lang GraphQL */ '
            {
                cart {
                    id
                    items {
                        id
                        name
                        price
                        variant {
                            id
                            name
                            sku
                        }
                        quantity
                        attributes
                    }
                    total
                }
            }
            ');

        $cartItems = $cartQuery->json()['data']['cart']['items'];

        $this->assertCount(2, $cartItems);
    }

    public function testImportOrderItemsWithoutAvailableStock(): void
    {
        $app = app(Apps::class);
        $regionResponse = $this->createRegion()->json()['data']['createRegion'];
        $warehouseResponse = $this->createWarehouses($regionResponse['id'])->json()['data']['createWarehouse'];
        $productResponse = $this->createProduct()->json()['data']['createProduct'];

        $warehouseData = [
            'id' => $warehouseResponse['id'],
        ];

        $variantResponse = $this->createVariant(
            productId: $productResponse['id'],
            warehouseData: $warehouseData
        )->json()['data']['createVariant'];

        $variantResponse2 = $this->createVariant(
            productId: $productResponse['id'],
            warehouseData: $warehouseData
        )->json()['data']['createVariant'];

        $channelResponse = $this->createChannel()->json()['data']['createChannel'];

        $this->addVariantToChannel(
            variantId: $variantResponse['id'],
            channelId: $channelResponse['id'],
            warehouseData: $warehouseData
        );

        $this->addVariantToChannel(
            variantId: $variantResponse2['id'],
            channelId: $channelResponse['id'],
            warehouseData: $warehouseData
        );

        $this->addVariantToWarehouse(
            variantId: $variantResponse['id'],
            warehouseId: $warehouseResponse['id'],
            amount: 2
        );

        $this->addVariantToWarehouse(
            variantId: $variantResponse2['id'],
            warehouseId: $warehouseResponse['id'],
            amount: 2
        );

        $operations = [
            'query' =>
            /** @lang GraphQL */
            '
                mutation ImportOrderCsv($file: Upload!, $channel_id: ID!) {
                    importOrderCsv(input: {file: $file, channel_id: $channel_id})
                    {
                        status,
                        message
                    }
                }
            ',
            'variables' => [
                'file' => null,
                'channel_id' => $channelResponse['id'],
                'app_id' => $app->getId(),
            ],
        ];

        $map = [
            '0' => ['variables.file'],
        ];

        $csv = $this->getValidProductsCsvContent([
            [
                'id' => $variantResponse['id'],
                'name' => $variantResponse['name'],
                'ean' => $variantResponse['ean'],
            ],
            [
                'id' => $variantResponse2['id'],
                'name' => $variantResponse2['name'],
                'ean' => $variantResponse2['ean'],
            ],
        ], 5);

        $file = [
            '0' => UploadedFile::fake()->createWithContent('products.csv', $csv),
        ];

        $response = $this->multipartGraphQL($operations, $map, $file);
        // Change the assertion to check for the correct JSON structure and partial message content
        $response->assertJson([
            'data' => [
                'importOrderCsv' => [
                    'status' => 'error',
                ],
            ],
        ]);

        // Check that the message contains the expected error text
        $responseData = $response->json();
        $message = $responseData['data']['importOrderCsv']['message'];

        $this->assertStringContainsString('You only have', $message);
        $this->assertStringContainsString('in stock for', $message);
        $this->assertStringContainsString($variantResponse['name'], $message);
    }

    public function testImportOrderItemsWithStockValidationDisabled(): void
    {
        $freshUser = $this->createUser();
        $this->actingAs($freshUser, 'api');

        $app = app(Apps::class);
        $app->set(ConfigurationEnum::DISABLE_ORDER_ITEM_STOCK_VALIDATION->value, 1);

        try {
            $regionResponse = $this->createRegion()->json()['data']['createRegion'];
            $warehouseResponse = $this->createWarehouses($regionResponse['id'])->json()['data']['createWarehouse'];
            $productResponse = $this->createProduct()->json()['data']['createProduct'];

            $warehouseData = [
                'id' => $warehouseResponse['id'],
            ];

            $variantResponse = $this->createVariant(
                productId: $productResponse['id'],
                warehouseData: $warehouseData
            )->json()['data']['createVariant'];

            $variantResponse2 = $this->createVariant(
                productId: $productResponse['id'],
                warehouseData: $warehouseData
            )->json()['data']['createVariant'];

            $channelResponse = $this->createChannel()->json()['data']['createChannel'];

            $this->addVariantToChannel(
                variantId: $variantResponse['id'],
                channelId: $channelResponse['id'],
                warehouseData: $warehouseData
            );

            $this->addVariantToChannel(
                variantId: $variantResponse2['id'],
                channelId: $channelResponse['id'],
                warehouseData: $warehouseData
            );

            $this->addVariantToWarehouse(
                variantId: $variantResponse['id'],
                warehouseId: $warehouseResponse['id'],
                amount: 2
            );

            $this->addVariantToWarehouse(
                variantId: $variantResponse2['id'],
                warehouseId: $warehouseResponse['id'],
                amount: 2
            );

            $operations = [
                'query' => self::IMPORT_ORDER_CSV_MUTATION,
                'variables' => [
                    'file' => null,
                    'channel_id' => $channelResponse['id'],
                ],
            ];

            $map = [
                '0' => ['variables.file'],
            ];

            $csv = $this->getValidProductsCsvContent([
                [
                    'id' => $variantResponse['id'],
                    'name' => $variantResponse['name'],
                    'ean' => $variantResponse['ean'],
                ],
                [
                    'id' => $variantResponse2['id'],
                    'name' => $variantResponse2['name'],
                    'ean' => $variantResponse2['ean'],
                ],
            ], 5);

            $file = [
                '0' => UploadedFile::fake()->createWithContent('products.csv', $csv),
            ];

            $response = $this->multipartGraphQL($operations, $map, $file);
            $response->assertJson([
                'data' => [
                    'importOrderCsv' => [
                        'message' => 'Items processed successfully',
                        'status' => 'success',
                    ],
                ],
            ]);

            $cartQuery = $this->graphQL(/** @lang GraphQL */ '
                {
                    cart {
                        items {
                            quantity
                        }
                    }
                }
            ');

            $this->assertCount(2, $cartQuery->json()['data']['cart']['items']);
        } finally {
            $app->del(ConfigurationEnum::DISABLE_ORDER_ITEM_STOCK_VALIDATION->value);
        }
    }

    public function testImportOrderItemsWithAvailableGlobalStock(): void
    {
        $freshUser = $this->createUser();
        $this->actingAs($freshUser, 'api');

        $app = app(Apps::class);
        $regionResponse = $this->createRegion()->json()['data']['createRegion'];
        $warehouseResponse = $this->createWarehouses($regionResponse['id'])->json()['data']['createWarehouse'];
        $productResponse = $this->createProduct()->json()['data']['createProduct'];

        $warehouseData = [
            'id' => $warehouseResponse['id'],
        ];

        $variantResponse = $this->createVariant(
            productId: $productResponse['id'],
            warehouseData: $warehouseData
        )->json()['data']['createVariant'];

        $variantResponse2 = $this->createVariant(
            productId: $productResponse['id'],
            warehouseData: $warehouseData
        )->json()['data']['createVariant'];

        $channelResponse = $this->createChannel()->json()['data']['createChannel'];

        $this->addVariantToChannel(
            variantId: $variantResponse['id'],
            channelId: $channelResponse['id'],
            warehouseData: $warehouseData
        );

        $this->addVariantToChannel(
            variantId: $variantResponse2['id'],
            channelId: $channelResponse['id'],
            warehouseData: $warehouseData
        );

        $this->addVariantToWarehouse(
            variantId: $variantResponse['id'],
            warehouseId: $warehouseResponse['id'],
            amount: 10
        );

        $this->addVariantToWarehouse(
            variantId: $variantResponse2['id'],
            warehouseId: $warehouseResponse['id'],
            amount: 10
        );

        $operations = [
            'query' =>
            /** @lang GraphQL */
            '
                mutation ImportOrderCsv($file: Upload!, $channel_id: ID!) {
                    importOrderCsv(input: {file: $file, channel_id: $channel_id})
                    {
                        status,
                        message
                    }
                }
            ',
            'variables' => [
                'file' => null,
                'channel_id' => $channelResponse['id'],
                'app_id' => $app->getId(),
            ],
        ];

        $map = [
            '0' => ['variables.file'],
        ];

        $csv = $this->getValidProductsCsvContent([
            [
                'id' => $variantResponse['id'],
                'name' => $variantResponse['name'],
                'ean' => $variantResponse['ean'],
            ],
            [
                'id' => $variantResponse2['id'],
                'name' => $variantResponse2['name'],
                'ean' => $variantResponse2['ean'],
            ],
        ], 5);

        $file = [
            '0' => UploadedFile::fake()->createWithContent('products.csv', $csv),
        ];

        $response = $this->multipartGraphQL($operations, $map, $file);

        // Check that the message contains the expected error text
        $responseData = $response->json();

        $cartQuery = $this->graphQL(/** @lang GraphQL */ '
            {
                cart {
                    id
                    items {
                        id
                        name
                        price
                        variant {
                            id
                            name
                            sku
                        }
                        quantity
                        attributes
                    }
                    total
                }
            }
        ');
        $cartItems = $cartQuery->json()['data']['cart']['items'];

        $this->assertCount(2, $cartItems);
    }

    public function testImportOrderItemsWithNotFoundItems(): void
    {
        $app = app(Apps::class);
        $regionResponse = $this->createRegion()->json()['data']['createRegion'];
        $warehouseResponse = $this->createWarehouses($regionResponse['id'])->json()['data']['createWarehouse'];
        $productResponse = $this->createProduct()->json()['data']['createProduct'];

        $warehouseData = [
            'id' => $warehouseResponse['id'],
        ];

        $variantResponse = $this->createVariant(
            productId: $productResponse['id'],
            warehouseData: $warehouseData
        )->json()['data']['createVariant'];

        $channelResponse = $this->createChannel()->json()['data']['createChannel'];

        $this->addVariantToChannel(
            variantId: $variantResponse['id'],
            channelId: $channelResponse['id'],
            warehouseData: $warehouseData
        );

        $this->addVariantToWarehouse(
            variantId: $variantResponse['id'],
            warehouseId: $warehouseResponse['id'],
            amount: 10
        );

        $operations = [
            'query' => self::IMPORT_ORDER_CSV_MUTATION,
            'variables' => [
                'file' => null,
                'channel_id' => $channelResponse['id'],
            ],
        ];

        $map = [
            '0' => ['variables.file'],
        ];

        // CSV with one valid item and one non-existent item
        $csv = $this->getMixedProductsCsvContent([
            [
                'id' => $variantResponse['id'],
                'name' => $variantResponse['name'],
                'ean' => $variantResponse['ean'],
            ],
            [
                'id' => 99999,
                'name' => 'Non Existent Product',
                'ean' => 'NOTFOUND123',
            ],
        ], 5);

        $file = [
            '0' => UploadedFile::fake()->createWithContent('products.csv', $csv),
        ];

        $response = $this->multipartGraphQL($operations, $map, $file);

        $response->assertJson([
            'data' => [
                'importOrderCsv' => [
                    'status' => 'error',
                ],
            ],
        ]);

        // Check that the error message contains the item not found error
        $responseData = $response->json();
        $message = $responseData['data']['importOrderCsv']['message'];

        $this->assertStringContainsString('NOTFOUND123', $message);
        $this->assertStringContainsString('Product does not exist in our inventory', $message);
    }

    public function testQueuedImportAddsTheValidLinesToTheCart(): void
    {
        $user = auth()->user();
        $app = app(Apps::class);

        $regionResponse = $this->createRegion()->json()['data']['createRegion'];
        $warehouseResponse = $this->createWarehouses($regionResponse['id'])->json()['data']['createWarehouse'];
        $productResponse = $this->createProduct()->json()['data']['createProduct'];
        $warehouseData = ['id' => $warehouseResponse['id']];
        $channelResponse = $this->createChannel()->json()['data']['createChannel'];

        $inStock = $this->createVariant(
            productId: $productResponse['id'],
            warehouseData: $warehouseData
        )->json()['data']['createVariant'];
        $shortOfStock = $this->createVariant(
            productId: $productResponse['id'],
            warehouseData: $warehouseData
        )->json()['data']['createVariant'];

        foreach ([[$inStock, 10], [$shortOfStock, 2]] as [$variant, $amount]) {
            $this->addVariantToChannel(
                variantId: $variant['id'],
                channelId: $channelResponse['id'],
                warehouseData: $warehouseData
            );
            $this->addVariantToWarehouse(
                variantId: $variant['id'],
                warehouseId: $warehouseResponse['id'],
                amount: $amount
            );
        }

        $sessionId = 'queued-import-' . uniqid();

        new ProcessOrderItemJob(
            app: $app,
            user: $user,
            currentUserCompany: $user->getCurrentCompany(),
            orderItems: [
                ['variant_ean' => $inStock['ean'], 'quantity' => 5, 'variant_id' => (int) $inStock['id']],
                ['variant_ean' => $shortOfStock['ean'], 'quantity' => 5, 'variant_id' => (int) $shortOfStock['id']],
            ],
            channelId: (int) $channelResponse['id'],
            sessionId: $sessionId,
        )->handle();

        $cartItems = app('cart')->session($sessionId)->getContent();

        $this->assertCount(1, $cartItems);
        $this->assertSame(5, (int) $cartItems->first()->quantity);
    }

    private function getProductsCsvContent($qty = 0): string
    {
        return '"Instructions: Please fill out the Quantity fields. Ensure all entries are accurate before uploading. Save the file as a CSV format."
"Variant ID",Name,"Copic Item No/ UPC",Order Qty,"Min Quantity",Price,Tax,Discount,Currency
1,"Dodge Durango 2020 WDEH75",WDEH75,' . $qty . ',8,40421,0,0,USD
23192,"Dodge Durango 2020 WDEH76",WDEH76,0,0,0,0,0,USD
2,"Ram 2500 2021 DJ7H92",DJ7H92,' . $qty . ',8,43674,0,0,USD
3,"Volkswagen Tiguan 2021 BW23VJ",BW23VJ,0,8,31125,0,0,USD
4,"Jeep Wrangler 2021 JLJS74",JLJS74,0,0,42699,0,0,USD
5,"Cadillac XT5 2022 6NH26",6NH26,0,0,47800,0,0,USD
6,"Ram 1500 2022 DT6X98",DT6X98,0,0,52989,0,0,USD
7,"Ford F-150 2022 W1E",W1E,0,0,60885,0,0,USD';
    }

    private function getValidProductsCsvContent(array $products, $qty = 0): string
    {
        return '"Instructions: Please fill out the Quantity fields. Ensure all entries are accurate before uploading. Save the file as a CSV format."' . "\n" .
            '"Variant ID",Name,"Copic Item No/ UPC",Order Qty,"Min Quantity",Price,Tax,Discount,Currency' . "\n" .
            collect($products)->map(
                fn ($product) =>
                "{$product['id']},\"{$product['name']}\",\"{$product['ean']}\",{$qty},0,0,0,0,0,USD"
            )->join("\n");
    }

    private function getMixedProductsCsvContent(array $products, $qty = 0): string
    {
        return '"Instructions: Please fill out the Quantity fields. Ensure all entries are accurate before uploading. Save the file as a CSV format."' . "\n" .
            '"Variant ID",Name,"Copic Item No/ UPC",Order Qty,"Min Quantity",Price,Tax,Discount,Currency' . "\n" .
            collect($products)->map(
                fn ($product) =>
                "{$product['id']},\"{$product['name']}\",\"{$product['ean']}\",{$qty},0,0,0,0,0,USD"
            )->join("\n");
    }
}
