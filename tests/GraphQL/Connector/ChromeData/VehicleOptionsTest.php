<?php

declare(strict_types=1);

namespace Tests\GraphQL\Connector\ChromeData;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\ChromeData\Enums\ConfigurationEnum;
use Kanvas\Enums\AppEnums;
use Kanvas\Inventory\Channels\Models\Channels;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\ProductsTypes\Models\ProductsTypes;
use Kanvas\Inventory\Support\Setup as InventorySetup;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Inventory\Variants\Models\VariantsChannels;
use Kanvas\Inventory\Variants\Models\VariantsWarehouses;
use Kanvas\Inventory\Warehouses\Models\Warehouses;
use Tests\TestCase;

final class VehicleOptionsTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem', 'inventory'];

    private Channels $channel;
    private Variants $variant;

    protected function setUp(): void
    {
        parent::setUp();

        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        new InventorySetup($app, auth()->user(), $company)->run();
        $this->channel = Channels::getDefault($company, $app);

        // Not its factory: that one creates a company, whose counter every parallel test waits on.
        $product = new Products()->forceFill([
            'apps_id' => $app->getId(),
            'companies_id' => $company->getId(),
            'users_id' => $company->users_id,
            'products_types_id' => ProductsTypes::fromApp($app)->fromCompany($company)->firstOrFail()->getId(),
            'name' => 'Vehicle',
            'is_published' => 1,
        ]);
        Products::withoutSyncingToSearch(fn () => $product->saveOrFail());
        $this->variant = Variants::withoutSyncingToSearch(fn () => Variants::factory()
            ->withProductId($product->getId())
            ->create(['sku' => 'WDD' . strtoupper(substr(uniqid(), -10)) . '1234']));
        $warehouse = Warehouses::fromApp($app)->fromCompany($company)->firstOrFail();
        $stock = VariantsWarehouses::updateOrCreate(
            ['products_variants_id' => $this->variant->getId(), 'warehouses_id' => $warehouse->getId()],
            ['quantity' => 1, 'price' => 100, 'sku' => $this->variant->sku, 'position' => 1, 'is_default' => 1],
        );
        VariantsChannels::updateOrCreate(
            ['product_variants_warehouse_id' => $stock->getId(), 'channels_id' => $this->channel->getId()],
            [
                'products_variants_id' => $this->variant->getId(),
                'warehouses_id' => $warehouse->getId(),
                'price' => 100,
                'discounted_price' => 0,
                'is_published' => 1,
            ],
        );

        $company->set(ConfigurationEnum::ACCOUNT_NUMBER->value, 'test_account');
        $company->set(ConfigurationEnum::ACCOUNT_SECRET->value, 'test_secret');
        Redis::setex('chromedata:vin:' . $this->variant->sku, 60, json_encode([
            'engine' => null,
            'basePrice' => null,
            'equipment' => ['Safety' => ['Back-Up Camera']],
        ]));
    }

    protected function tearDown(): void
    {
        Redis::del('chromedata:vin:' . $this->variant->sku);
        $company = auth()->user()->getCurrentCompany();
        $company->del(ConfigurationEnum::ACCOUNT_NUMBER->value);
        $company->del(ConfigurationEnum::ACCOUNT_SECRET->value);

        parent::tearDown();
    }

    public function testItListsWhatAPublishedVehicleCameWith(): void
    {
        $this->askFor($this->ownServer())->assertJsonPath('data.vehicleOptions', [
            ['name' => 'Safety', 'items' => ['Back-Up Camera']],
        ]);
    }

    public function testOptionsUseTheAppAccountWhenTheDealerHasNone(): void
    {
        $key = ConfigurationEnum::ACCOUNT_NUMBER->value;
        auth()->user()->getCurrentCompany()->del($key);
        $app = app(Apps::class);
        $app->set($key, 'test_account');

        try {
            $this->askFor($this->ownServer())->assertJsonPath('data.vehicleOptions.0.items', ['Back-Up Camera']);
        } finally {
            $app->del($key);
        }
    }

    public function testAVehicleNotPublishedInTheChannelIsNotRead(): void
    {
        VariantsChannels::where('products_variants_id', $this->variant->getId())->update(['is_published' => 0]);

        $this->askFor($this->ownServer())->assertJsonPath('data.vehicleOptions', []);
    }

    public function testOnlyOurServersMayAsk(): void
    {
        $response = $this->askFor([]);

        $this->assertNotEmpty($response->json('errors'));
        $this->assertNull($response->json('data.vehicleOptions'));
    }

    private function askFor(array $headers): TestResponse
    {
        return $this->graphQL(
            'query ($channel: ID!, $vin: String!) { vehicleOptions(channel_id: $channel, vin: $vin) { name items } }',
            ['channel' => $this->channel->uuid, 'vin' => $this->variant->sku],
            [],
            $headers
        );
    }

    /**
     * @return array<string, string>
     */
    private function ownServer(): array
    {
        return [AppEnums::KANVAS_APP_KEY_HEADER->getValue() => app(Apps::class)->keys()->first()->client_secret_id];
    }
}
