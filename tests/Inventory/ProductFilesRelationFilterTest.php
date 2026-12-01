<?php

declare(strict_types=1);

namespace Tests\Inventory;

use Kanvas\Apps\Models\Apps;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\Variants\Models\Variants;
use Tests\TestCase;

/**
 * No DatabaseTransactions on purpose. The filter reads the ecosystem file tables from the inventory
 * connection: a file row inside an open ecosystem transaction is uncommitted to it, and an open
 * inventory transaction pins a snapshot taken before the file row was committed.
 */
final class ProductFilesRelationFilterTest extends TestCase
{
    public function testProductsCanBeFilteredByVariantsWithoutFiles(): void
    {
        [$withFile, $withoutFile] = $this->createProductWithAndWithoutVariantFile();

        $ids = Products::query()
            ->whereIn('id', [$withFile->getId(), $withoutFile->getId()])
            ->whereHas('variants.files', null, '<', 1)
            ->pluck('id')
            ->all();

        $this->assertSame([$withoutFile->getId()], $ids);
    }

    public function testVariantsCanBeFilteredByHavingFiles(): void
    {
        [$withFile, $withoutFile] = $this->createProductWithAndWithoutVariantFile();

        $ids = Variants::query()
            ->whereIn('products_id', [$withFile->getId(), $withoutFile->getId()])
            ->whereHas('files')
            ->pluck('products_id')
            ->all();

        $this->assertSame([$withFile->getId()], $ids);
    }

    /**
     * The `HAS` condition from Sentry KANVAS-ECOSYSTEM-71S, narrowed to this test's two products.
     */
    public function testProductsQueryCountsProductsWhoseVariantsHaveNoFiles(): void
    {
        [$withFile, $withoutFile] = $this->createProductWithAndWithoutVariantFile();

        $response = $this->graphQL(
            '
            query productsCount($first: Int!, $where: QueryProductsWhereWhereConditions) {
                products(first: $first, where: $where) {
                    data { id }
                    paginatorInfo { total }
                }
            }',
            [
                'first' => 10,
                'where' => [
                    'AND' => [
                        [
                            'column' => 'ID',
                            'operator' => 'IN',
                            'value' => [$withFile->getId(), $withoutFile->getId()],
                        ],
                        [
                            'HAS' => [
                                'relation' => 'variants.files',
                                'amount' => 1,
                                'operator' => 'LT',
                            ],
                        ],
                    ],
                ],
            ]
        );

        $response->assertSuccessful();
        $response->assertJsonMissingPath('errors');
        $response->assertJsonPath('data.products.paginatorInfo.total', 1);
        $response->assertJsonPath('data.products.data.0.id', (string) $withoutFile->getId());
    }

    /**
     * @return array{0: Products, 1: Products}
     */
    private function createProductWithAndWithoutVariantFile(): array
    {
        $withFile = $this->createProduct();
        $withoutFile = $this->createProduct();

        $withFile->variants()
            ->firstOrFail()
            ->addFileFromUrl('https://example.com/photo-' . uniqid() . '.jpg', 'photo');

        return [$withFile, $withoutFile];
    }

    private function createProduct(): Products
    {
        /** @var Products $product */
        $product = Products::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->create(['is_published' => 1, 'is_deleted' => 0]);

        return $product;
    }
}
