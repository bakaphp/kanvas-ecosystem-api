<?php

declare(strict_types=1);

namespace Tests\Souk\Orders;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Souk\Orders\Services\OrderItemService;
use Tests\Connectors\Traits\HasThrowawayApp;
use Tests\TestCase;

/**
 * A UPC is the same in every tenant that sells the product, so the CSV order import must only resolve it
 * against the current app's catalog.
 */
class OrderItemServiceTenantScopeTest extends TestCase
{
    use DatabaseTransactions;
    use HasThrowawayApp;

    protected array $connectionsToTransact = [null, 'inventory'];

    private function service(): OrderItemService
    {
        $user = auth()->user();

        return new OrderItemService(app(Apps::class), $user, $user->getCurrentCompany());
    }

    private function makeVariant(int $appId, string $ean): Variants
    {
        $company = auth()->user()->getCurrentCompany();
        $current = app(Apps::class);

        // The product factory also creates a default variant, so both models must skip search sync.
        $variant = Products::withoutSyncingToSearch(
            fn () => Variants::withoutSyncingToSearch(function () use ($appId, $company, $ean) {
                $product = Products::factory()
                    ->withAppId($appId)
                    ->withCompanyId($company->getId())
                    ->create();

                return Variants::factory()
                    ->withProductId($product->getId())
                    ->withAppId($appId)
                    ->create(['ean' => $ean, 'barcode' => 'BC-' . $ean]);
            })
        );

        // Creating an app, and the jobs a variant runs synchronously in tests, rebind Apps to the variant's app.
        app()->instance(Apps::class, $current);

        return $variant;
    }

    private function foreignAppId(): int
    {
        $current = app(Apps::class);
        $foreign = $this->freshApp();
        app()->instance(Apps::class, $current);

        return $foreign->getId();
    }

    public function testResolvesTheCurrentAppsVariantWhenAnotherAppSharesTheUpc(): void
    {
        $upc = '4511338' . random_int(100000, 999999);
        $this->makeVariant($this->foreignAppId(), $upc);
        $own = $this->makeVariant(app(Apps::class)->getId(), $upc);

        $result = $this->service()->getValidOrderItems([
            ['variant_ean' => $upc, 'quantity' => 3],
        ]);

        $this->assertSame([], $result['errors']);
        $this->assertCount(1, $result['validItems']);
        $this->assertSame($own->getId(), $result['validItems'][0]['variant_id']);
    }

    public function testDoesNotMatchAVariantThatOnlyExistsInAnotherApp(): void
    {
        $upc = '4511338' . random_int(100000, 999999);
        $foreign = $this->makeVariant($this->foreignAppId(), $upc);

        $byEan = $this->service()->getValidOrderItems([
            ['variant_ean' => $upc, 'quantity' => 3],
        ]);
        $byBarcode = $this->service()->getValidOrderItems([
            ['variant_ean' => $foreign->barcode, 'quantity' => 3],
        ]);

        $this->assertSame([], $byEan['validItems']);
        $this->assertStringContainsString('Product does not exist in our inventory', $byEan['errors'][0]);
        $this->assertSame([], $byBarcode['validItems']);
    }

    public function testSkipsVariantIdsThatAreMissingOrBelongToAnotherApp(): void
    {
        $foreign = $this->makeVariant($this->foreignAppId(), '4511338' . random_int(100000, 999999));

        $result = $this->service()->processOrderItems([
            ['variant_id' => $foreign->getId(), 'quantity' => 3],
            ['variant_id' => PHP_INT_MAX, 'quantity' => 3],
        ], channelId: 0);

        $this->assertSame([], $result['validItems']);
        $this->assertSame([], $result['errors']);
    }
}
