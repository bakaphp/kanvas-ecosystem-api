<?php

declare(strict_types=1);

namespace Tests\Connectors\NetSuite;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\NetSuite\Actions\SyncNetSuiteCustomerItemsListAction;
use Kanvas\Connectors\NetSuite\Enums\CustomFieldEnum;
use Kanvas\Inventory\Products\Factories\ProductFactory;
use Kanvas\Inventory\Support\Setup as InventorySetup;
use Kanvas\Inventory\Variants\Actions\AddToWarehouseAction;
use Kanvas\Inventory\Variants\DataTransferObject\VariantsWarehouses as VariantsWarehousesData;
use Kanvas\Inventory\Variants\Factories\VariantFactory;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Inventory\Variants\Models\VariantsChannels;
use Kanvas\Inventory\Warehouses\Models\Warehouses;
use Kanvas\Users\Models\Users;
use Tests\Connectors\Traits\HasThrowawayCompany;
use Tests\TestCase;

/**
 * The customer's NetSuite price list is the whole truth for their channel: an item that left the list must
 * leave the channel, or its old price keeps winning over the default one.
 */
class SyncNetSuiteCustomerItemsListActionTest extends TestCase
{
    use DatabaseTransactions;
    use HasThrowawayCompany;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'inventory'];

    private Apps $kanvasApp;
    private Users $kanvasUser;
    private Companies $seller;
    private Companies $buyer;
    private Warehouses $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var Users $user */
        $user = auth()->user();
        $this->kanvasUser = $user;
        $this->kanvasApp = app(Apps::class);
        $this->seller = $this->freshCompany();
        new InventorySetup($this->kanvasApp, $user, $this->seller)->run();
        $this->buyer = $this->freshCompany();
        $this->warehouse = Warehouses::fromApp($this->kanvasApp)->fromCompany($this->seller)->firstOrFail();
    }

    public function testAnItemRemovedFromTheNetSuiteListLeavesTheCustomerChannel(): void
    {
        $kept = $this->variantWithBarcode('KEEP-' . uniqid());
        $dropped = $this->variantWithBarcode('DROP-' . uniqid());

        $this->sync([
            $this->priceRow($kept->barcode, 3.14),
            $this->priceRow($dropped->barcode, 5.00),
        ]);

        $result = $this->sync([
            $this->priceRow($kept->barcode, 3.14),
        ]);

        $this->assertSame(1, $result['total_removed']);
        $this->assertSame(3.14, (float) $this->channelPrice($kept, $result['channel']));
        $this->assertFalse(
            VariantsChannels::withTrashed()
                ->where('channels_id', $result['channel'])
                ->where('products_variants_id', $dropped->getId())
                ->exists()
        );
        // The pricing path reads the pivot without the soft-delete filter, so the row must be gone, not hidden.
        $this->assertNull($this->channelPrice($dropped, $result['channel']));
        $this->assertSame(1, $this->buyer->get(CustomFieldEnum::NET_SUITE_ITEMS_LAST_SYNC->value)['removed']);
    }

    public function testAnItemMissingFromKanvasDoesNotRemoveListedPrices(): void
    {
        $kept = $this->variantWithBarcode('KEEP-' . uniqid());

        $result = $this->sync([
            $this->priceRow($kept->barcode, 3.14),
            $this->priceRow('NOT-IN-KANVAS-' . uniqid(), 9.99),
        ]);

        $this->assertSame(0, $result['total_removed']);
        $this->assertSame(1, $result['total_missed']);
        $this->assertSame(3.14, (float) $this->channelPrice($kept, $result['channel']));
    }

    /**
     * @param list<array<string, string>> $itemPricingList
     *
     * @return array<string, mixed>
     */
    private function sync(array $itemPricingList): array
    {
        return new SyncNetSuiteCustomerItemsListAction(
            $this->kanvasApp,
            $this->seller,
            $this->buyer,
            $itemPricingList
        )->execute();
    }

    /**
     * @return array<string, string>
     */
    private function priceRow(string $barcode, float $price): array
    {
        return ['item_display' => $barcode, 'price' => (string) $price];
    }

    private function channelPrice(Variants $variant, int $channelId): mixed
    {
        return $variant->channels()->where('channels_id', $channelId)->value('price');
    }

    private function variantWithBarcode(string $barcode): Variants
    {
        $product = ProductFactory::new()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->seller->getId())
            ->withUserId($this->kanvasUser->getId())
            ->create();

        $variant = VariantFactory::new()
            ->withProductId($product->getId())
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->seller->getId())
            ->withUserId($this->kanvasUser->getId())
            ->create(['barcode' => $barcode]);

        new AddToWarehouseAction(
            $variant,
            $this->warehouse,
            new VariantsWarehousesData(
                variant: $variant,
                warehouse: $this->warehouse,
                quantity: 12,
                price: 2.90,
                sku: (string) $variant->sku,
            )
        )->execute();

        return $variant;
    }
}
