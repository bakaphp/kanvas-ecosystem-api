<?php

declare(strict_types=1);

namespace Tests\Connectors\NetSuite;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\NetSuite\Enums\CustomFieldEnum;
use Kanvas\Connectors\NetSuite\Services\NetSuiteQuoteService;
use Kanvas\Inventory\Products\Factories\ProductFactory;
use Kanvas\Inventory\Regions\Models\Regions;
use Kanvas\Inventory\Support\Setup as InventorySetup;
use Kanvas\Inventory\Variants\Actions\AddToWarehouseAction;
use Kanvas\Inventory\Variants\DataTransferObject\VariantsWarehouses as VariantsWarehousesData;
use Kanvas\Inventory\Variants\Factories\VariantFactory;
use Kanvas\Inventory\Warehouses\Actions\CreateWarehouseAction;
use Kanvas\Inventory\Warehouses\DataTransferObject\Warehouses as WarehousesDto;
use Kanvas\Inventory\Warehouses\Models\Warehouses;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Orders\Models\OrderItem;
use Kanvas\Users\Models\Users;
use NetSuite\Classes\Address;
use Tests\TestCase;

/**
 * What a quote carries from an approved customer PO: the dock the customer wrote, and the location the
 * stock was taken from.
 */
class NetSuiteQuoteServiceTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'inventory'];

    private Apps $kanvasApp;
    private Users $user;
    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        /** @var Users $user */
        $user = auth()->user();
        $this->user = $user;
        $this->company = $user->getCurrentCompany();
        new InventorySetup($this->kanvasApp, $user, $this->company)->run();
    }

    public function testTheShipToOnThePoBecomesTheQuotesShippingAddress(): void
    {
        $order = new Order();
        $order->metadata = ['customer_po' => ['ship_to' => [
            'name' => 'Art Supply Depo - Branch 2',
            'address' => '12 Dock Rd',
            'city' => 'Austin',
            'state' => 'TX',
            'zip' => '78701',
        ]]];

        $address = $this->service()->shippingAddress($order);

        $this->assertInstanceOf(Address::class, $address);
        $this->assertSame('Art Supply Depo - Branch 2', $address->addressee);
        $this->assertSame('12 Dock Rd', $address->addr1);
        $this->assertSame('78701', $address->zip);
        $this->assertNull($this->service()->shippingAddress(new Order()), 'No ship-to keeps the customer\'s default.');
    }

    public function testALineShipsFromTheWarehouseItsStockWasTakenFrom(): void
    {
        $first = $this->warehouse('PoFirst', location: '4');
        $second = $this->warehouse('PoSecond', location: '7');
        $variant = VariantFactory::new()
            ->withProductId(ProductFactory::new()
                ->withAppId($this->kanvasApp->getId())
                ->withCompanyId($this->company->getId())
                ->withUserId($this->user->getId())
                ->create()
                ->getId())
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->withUserId($this->user->getId())
            ->create();

        foreach ([$first, $second] as $warehouse) {
            new AddToWarehouseAction(
                $variant,
                $warehouse,
                new VariantsWarehousesData(
                    variant: $variant,
                    warehouse: $warehouse,
                    quantity: 10,
                    price: 2.90,
                    sku: (string) $variant->sku,
                )
            )->execute();
        }

        $item = new OrderItem();
        $item->variant_id = $variant->getId();
        $item->metadata = ['warehouses_id' => $second->getId()];

        $this->assertSame('7', $this->service()->location($item));

        $item->metadata = null;
        $this->assertSame('4', $this->service()->location($item), 'Without a warehouse the first row decides.');
    }

    private function warehouse(string $name, string $location): Warehouses
    {
        $warehouse = new CreateWarehouseAction(
            new WarehousesDto(
                company: $this->company,
                user: $this->user,
                app: $this->kanvasApp,
                region: Regions::fromApp($this->kanvasApp)->fromCompany($this->company)->firstOrFail(),
                name: $name . uniqid(),
            ),
            $this->user
        )->execute();
        $warehouse->set(CustomFieldEnum::NET_SUITE_LOCATION_ID->value, $location);

        return $warehouse;
    }

    private function service(): object
    {
        return new class ($this->kanvasApp, $this->company) extends NetSuiteQuoteService {
            public function shippingAddress(Order $order): ?Address
            {
                return $this->shippingAddressFor($order);
            }

            public function location(OrderItem $item): string
            {
                return $this->locationFor($item);
            }
        };
    }
}
