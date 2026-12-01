<?php

declare(strict_types=1);

namespace Tests\Scribe\SalesOrders\Intake\Concerns;

use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\NetSuite\Actions\SyncNetSuiteCustomerItemsListAction;
use Kanvas\Guild\Organizations\Actions\LinkOrganizationToCompanyAction;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Inventory\Products\Factories\ProductFactory;
use Kanvas\Inventory\Support\Setup as InventorySetup;
use Kanvas\Inventory\Variants\Actions\AddToWarehouseAction;
use Kanvas\Inventory\Variants\DataTransferObject\VariantsWarehouses as VariantsWarehousesData;
use Kanvas\Inventory\Variants\Factories\VariantFactory;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Inventory\Warehouses\Models\Warehouses;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoConfigurationEnum;
use Kanvas\Souk\Enums\ConfigurationEnum as SoukConfigurationEnum;
use Kanvas\Users\Models\Users;
use Tests\Connectors\Traits\HasThrowawayCompany;
use Tests\Scribe\SalesOrders\Intake\Fakes\FakeErpCatalog;

/**
 * A seller with a catalog and a warehouse, and one B2B client: its own company (where its prices live and its
 * portal orders go) and its organization on the seller's books, linked. The fake ERP and the client-price switch
 * are app settings, so a test using this is serial.
 */
trait BuildsCustomerPoTenant
{
    use HasThrowawayCompany;

    protected Apps $kanvasApp;
    protected Users $user;
    protected Companies $seller;
    protected Companies $clientCompany;
    protected Organization $customer;
    protected Warehouses $warehouse;

    protected function buildCustomerPoTenant(): void
    {
        /** @var Users $user */
        $user = auth()->user();
        $this->user = $user;
        $this->kanvasApp = app(Apps::class);
        $this->seller = $this->freshCompany();
        new InventorySetup($this->kanvasApp, $user, $this->seller)->run();
        $this->warehouse = Warehouses::fromApp($this->kanvasApp)->fromCompany($this->seller)->firstOrFail();

        $this->clientCompany = $this->freshCompany();
        $this->clientCompany->name = 'Art Supply Depo ' . uniqid();
        $this->clientCompany->email = 'buyer-' . uniqid() . '@client.test';
        $this->clientCompany->saveOrFail();

        /** @var Organization $customer */
        $customer = Organization::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->seller->getId(),
            'users_id' => $user->getId(),
            'name' => $this->clientCompany->name,
            'email' => $this->clientCompany->email,
        ]);
        $this->customer = new LinkOrganizationToCompanyAction($customer, $this->clientCompany)->execute();

        FakeErpCatalog::reset();
        FakeErpCatalog::$syncedAt = Carbon::now();
        config(['scribe.customer_po_erp_catalogs.fake' => FakeErpCatalog::class]);
        $this->kanvasApp->set(CustomerPoConfigurationEnum::ERP->value, 'fake');
        $this->kanvasApp->set(SoukConfigurationEnum::COMPANY_CUSTOM_CHANNEL_PRICING->value, 1);
    }

    protected function tearDownCustomerPoTenant(): void
    {
        $this->kanvasApp->del(CustomerPoConfigurationEnum::ERP->value);
        $this->kanvasApp->del(SoukConfigurationEnum::COMPANY_CUSTOM_CHANNEL_PRICING->value);
        FakeErpCatalog::reset();
    }

    /**
     * The client's own prices, as the ERP's customer item sync writes them.
     *
     * @param array<string, float> $prices barcode → client price
     */
    protected function clientPrices(array $prices): void
    {
        new SyncNetSuiteCustomerItemsListAction(
            $this->kanvasApp,
            $this->seller,
            $this->clientCompany,
            array_map(
                fn (string $barcode, float $price): array => ['item_display' => $barcode, 'price' => (string) $price],
                array_keys($prices),
                $prices,
            ),
        )->execute();
    }

    protected function variant(string $barcode, float $stock = 50, float $price = 2.90): Variants
    {
        $product = ProductFactory::new()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->seller->getId())
            ->withUserId($this->user->getId())
            ->create();

        $variant = VariantFactory::new()
            ->withProductId($product->getId())
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->seller->getId())
            ->withUserId($this->user->getId())
            ->create(['barcode' => $barcode, 'ean' => $barcode]);

        new AddToWarehouseAction(
            $variant,
            $this->warehouse,
            new VariantsWarehousesData(
                variant: $variant,
                warehouse: $this->warehouse,
                quantity: $stock,
                price: $price,
                sku: (string) $variant->sku,
            )
        )->execute();

        return $variant;
    }

    /**
     * @param list<array{0: string, 1: string, 2: int, 3: string, 4: string}> $rows UPC, name, qty, price, total
     */
    protected function csv(array $rows): string
    {
        $lines = ['UPC,Name,Qty,Price,Total', ...array_map(fn (array $row): string => implode(',', $row), $rows)];

        return implode("\n", $lines) . "\n";
    }
}
