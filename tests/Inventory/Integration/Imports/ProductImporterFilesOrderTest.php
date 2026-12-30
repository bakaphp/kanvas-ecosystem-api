<?php

declare(strict_types=1);

namespace Tests\Inventory\Integration\Imports;

use App\GraphQL\Ecosystem\Queries\Filesystem\FilesystemQuery;
use GraphQL\Type\Definition\ResolveInfo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Inventory\Importer\Actions\ProductImporterAction;
use Kanvas\Inventory\Importer\DataTransferObjects\ProductImporter;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\Variants\Models\Variants;
use Mockery;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;
use Tests\TestCase;
use Throwable;

/**
 * A dealer feed (vAuto) lists a car's photos in display order, and re-sends the whole list every
 * day with photos added, dropped and moved. The product and its variant must show them in the
 * feed's order, including after a re-import.
 */
final class ProductImporterFilesOrderTest extends TestCase
{
    use DatabaseTransactions;
    use ProductImportFixtures;

    // Not `inventory`: CreateProductAction opens its own retryable transaction there.
    protected $connectionsToTransact = [null, 'ecosystem'];

    public function testImportKeepsTheFeedPhotoOrderOnProductAndVariant(): void
    {
        $photos = $this->photoUrls(['front', 'side', 'rear', 'interior']);

        $product = $this->import($this->payload($photos));

        $this->assertSame($photos, $this->productUrls($product));
        $this->assertSame($photos, $this->variantUrls($product));
    }

    public function testReimportFollowsTheNewOrderAndDropsPhotosTheFeedNoLongerSends(): void
    {
        [$front, $side, $rear, $interior] = $this->photoUrls(['front', 'side', 'rear', 'interior']);

        $payload = $this->payload([$front, $side, $rear]);
        $this->import($payload);

        // Rear moves to the front, a new photo arrives in the middle, side is dropped.
        $reordered = [$rear, $interior, $front];
        $product = $this->import($this->payload($reordered, $payload));

        $this->assertSame($reordered, $this->productUrls($product));
        $this->assertSame($reordered, $this->variantUrls($product));
    }

    public function testAFailedReimportLeavesThePreviousPhotosAttached(): void
    {
        [$front, $side] = $this->photoUrls(['front', 'side']);

        $payload = $this->payload([$front, $side]);
        $product = $this->import($payload);

        // Photo links are on another connection than the import's transaction, so a photo dropped
        // before a later step throws would stay dropped after the rollback.
        $failing = $this->payload([$side], $payload);
        $failing['productType'] = ['id' => PHP_INT_MAX];

        $failed = false;

        try {
            $this->import($failing);
        } catch (Throwable) {
            $failed = true;
        }

        $this->assertTrue($failed, 'The import was expected to fail on the unknown product type.');
        $this->assertSame([$front, $side], $this->productUrls($product));
        $this->assertSame([$front, $side], $this->variantUrls($product));
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function photoUrls(array $names): array
    {
        $batch = uniqid();

        return array_map(fn (string $name) => "https://example.com/vehicle-media/{$batch}-{$name}.jpg", $names);
    }

    /**
     * @param list<string> $urls
     * @param array<string, mixed>|null $previous the first import's payload, so a re-import hits the same product
     *
     * @return array<string, mixed>
     */
    private function payload(array $urls, ?array $previous = null): array
    {
        $files = array_map(fn (string $url) => ['url' => $url, 'name' => basename($url)], $urls);
        $slug = $previous['slug'] ?? 'photo-order-' . uniqid();
        $sku = $previous['sku'] ?? 'PHOTO-ORDER-' . uniqid();

        return [
            'name' => 'Photo Order Vehicle',
            'slug' => $slug,
            'sku' => $sku,
            'files' => $files,
            'variants' => [
                [
                    'name' => 'Photo Order Vehicle',
                    'sku' => $sku,
                    'files' => $files,
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function import(array $payload): Products
    {
        $user = auth()->user();
        $app = app(Apps::class);
        $company = $user->getCurrentCompany();

        new ProductImporterAction(
            ProductImporter::from($payload),
            $company,
            $user,
            $this->makeRegion($company, $app, $user),
            $app,
        )->execute();

        $product = $this->findImportedProduct($payload['slug'], $app, $company);
        $this->assertNotNull($product);

        return $product;
    }

    /**
     * @return list<string>
     */
    private function productUrls(Products $product): array
    {
        return $this->urlsFromEveryReadPath(Products::query()->whereKey($product->getId()));
    }

    /**
     * @return list<string>
     */
    private function variantUrls(Products $product): array
    {
        return $this->urlsFromEveryReadPath(Variants::query()->where('products_id', $product->getId()));
    }

    /**
     * Read through each path the API and the cache use, so none can fall back to index order.
     *
     * @return list<string>
     */
    private function urlsFromEveryReadPath(Builder $entityQuery): array
    {
        $entity = (clone $entityQuery)->firstOrFail();
        $urls = $entity->getFiles()->pluck('url')->all();

        $resolved = new FilesystemQuery()->getFileByGraphType(
            $entity,
            [],
            Mockery::mock(GraphQLContext::class),
            Mockery::mock(ResolveInfo::class)
        );
        $eagerLoaded = (clone $entityQuery)->with('filesForGraphType')->firstOrFail();

        $this->assertSame($urls, $entity->files()->pluck('filesystem.url')->all(), 'files() relation');
        $this->assertSame($urls, $entity->getFilesQueryBuilder()->pluck('url')->all(), 'cache rebuild query');
        $this->assertSame($urls, $resolved->pluck('url')->all(), 'GraphQL files resolver');
        $this->assertSame($urls, $eagerLoaded->filesForGraphType->pluck('url')->all(), 'eager-loaded files');

        return $urls;
    }
}
