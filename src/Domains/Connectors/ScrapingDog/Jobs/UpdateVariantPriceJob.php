<?php

declare(strict_types=1);

namespace Kanvas\Connectors\ScrapingDog\Jobs;

use App\GraphQL\Inventory\Types\ChannelInfoType;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Connectors\Gemini\Actions\TranslateToSpanishAction;
use Kanvas\Connectors\ScrapingDog\Actions\CreateProductAction;
use Kanvas\Connectors\ScrapingDog\Repositories\ScrapingDogRepository;
use Kanvas\Connectors\ScrapingDog\Services\ProductVariantService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Inventory\Channels\Models\Channels;
use Kanvas\Inventory\Products\DataTransferObject\Product as ProductDto;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Inventory\Variants\Services\VariantService;
use Kanvas\Inventory\Warehouses\Models\Warehouses;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Jobs\ProcessWebhookJob;
use Override;
use Throwable;

#[WorkflowAction]
class UpdateVariantPriceJob extends ProcessWebhookJob
{
    use KanvasJobsTrait;

    protected const int RELATED_VARIANTS_RESPONSE_LIMIT = 20;
    // Outlasts the worst case of `max_attempts` scrapes plus the image downloads, so a second caller never
    // gets the lock while the first is still replacing files.
    protected const int UPDATE_LOCK_SECONDS = 600;
    protected const int UPDATE_LOCK_WAIT_SECONDS = 60;
    public Channels $channel;
    public Warehouses $warehouse;
    public CompaniesBranches $companiesBranches;

    #[Override]
    public function execute(): array
    {
        $this->channel = Channels::getById($this->receiver->configuration['channel_id']);
        $this->warehouse = Warehouses::getById($this->receiver->configuration['warehouse_id']);
        $maxAttempts = $this->receiver->configuration['max_attempts'] ?? 3;
        $minutesForUpdate = $this->receiver->configuration['minutes_for_update'] ?? 30;

        $request = $this->webhookRequest->payload;
        $sku = $request['sku'];

        $key = 'update_v1_' . $sku . ':' . $this->receiver->app->getId();
        if (isset($request['forgot_cache'])) {
            Cache::forget($key);
        }

        // The storefront asks for the same SKU several times at once and Cache::remember() lets every caller run
        // the update; their parallel writes to the variant's files deadlock.
        try {
            return Cache::lock($key . ':lock', static::UPDATE_LOCK_SECONDS)->block(
                static::UPDATE_LOCK_WAIT_SECONDS,
                fn () => Cache::remember(
                    $key,
                    $minutesForUpdate,
                    fn () => $this->updateWithRetries($sku, $maxAttempts)
                )
            );
        } catch (LockTimeoutException) {
            return Cache::get($key) ?? [];
        }
    }

    private function updateWithRetries(string $sku, int $maxAttempts): array
    {
        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            try {
                $result = $this->updateVariant($sku);

                if (! empty($result)) {
                    return $result;
                }
            } catch (Throwable) {
            }
        }

        return [];
    }

    /**
     * @param list<array{url: string, name: string}> $files
     */
    private function hasSameFiles(Variants $variant, array $files): bool
    {
        $current = $variant->getFiles()->pluck('field_name', 'url')->sortKeys()->all();
        $incoming = collect($files)->pluck('name', 'url')->sortKeys()->all();

        return $current === $incoming;
    }

    protected function updateVariant(string $sku): array
    {
        $repository = new ScrapingDogRepository($this->receiver->app);
        $product = $repository->getByAsin($sku);

        $productVariantService = new ProductVariantService(
            $this->channel,
            $this->warehouse,
            $this->receiver->user,
        );

        $mappedProduct = $productVariantService->mapProduct($product);
        $appId = $this->receiver->app->getId();
        $desiredSlug = $mappedProduct['slug'];

        $productModel = Products::where('apps_id', $appId)
            ->whereIn('slug', [$desiredSlug, $sku])
            ->orderByRaw('slug = ? DESC', [$desiredSlug])
            ->withTrashed()
            ->first();

        if ($productModel && $productModel->is_deleted) {
            $productModel->is_deleted = false;
            $productModel->save();
        }

        if ($productModel && $productModel->slug !== $desiredSlug) {
            $productModel->update(['slug' => $desiredSlug]);
        }

        try {
            if (! $productModel) {
                $dto = ProductDto::from([
                    'app' => $this->receiver->app,
                    'company' => $this->receiver->company,
                    'user' => $this->receiver->user,
                    'name' => $mappedProduct['name'],
                    'description' => $mappedProduct['description'],
                    'categories' => $mappedProduct['categories'],
                    'slug' => $mappedProduct['slug'],
                ]);
                $productModel = (new CreateProductAction(
                    $dto,
                    $this->receiver->user
                ))->execute();
            }

            // return $product;
            $variant = Variants::where('sku', $sku)
                ->where('apps_id', $this->receiver->app->getId())
                ->first();

            if (! $variant) {
                $newVariant = array_merge($mappedProduct, [
                    'sku' => $sku,
                    'slug' => $sku,
                    'source_id' => $sku,
                    'channels' => [[
                        'price' => $mappedProduct['price'],
                        'discounted_price' => $mappedProduct['discountPrice'],
                        'is_published' => true,
                        'warehouses_id' => $this->warehouse->getId(),
                        'channels_id' => $this->channel->getId(),
                    ]],
                ]);

                $variant = VariantService::createVariantsFromArray(
                    $productModel,
                    [$newVariant],
                    $this->receiver->user
                )[0];

                $variant->setTranslation('name', 'es', TranslateToSpanishAction::execute($variant->name) ?? $variant->name);
                $variant->setTranslation('description', 'es', TranslateToSpanishAction::execute($variant->description) ?? $variant->description);
            } else {
                $variant->updatePriceInChannel(
                    $this->channel,
                    (float) $mappedProduct['price'],
                    (float) $mappedProduct['discountPrice']
                );
            }

            $customDict = collect($mappedProduct['custom_fields'])
                ->pluck('data', 'name')
                ->only(['product_information', 'feature_bullets'])
                ->all();

            $variant->set('product_information', $customDict['product_information']);
            $variant->set('feature_bullets', $customDict['feature_bullets']);

            if (! empty($mappedProduct['files']) && ! $this->hasSameFiles($variant, $mappedProduct['files'])) {
                $variant->deleteFiles();
                foreach ($mappedProduct['files'] as $file) {
                    $variant->addFileFromUrl($file['url'], $file['name']);
                }
            }

            $variantData = [
                'id' => $variant->getId(),
                'uuid' => $variant->uuid,
                'name' => $variant->name,
                'slug' => $variant->slug,
                'sku' => $variant->sku,
                'products_id' => $variant->products_id,
                'channel' => new ChannelInfoType()->price($variant, []),
                'product' => Products::query()
                    ->withTrashed()
                    ->select(['id', 'uuid', 'name', 'slug'])
                    ->where('id', $variant->products_id)
                    ->first(),
            ];

            $variants = Variants::query()
                ->select(['id', 'uuid', 'name', 'slug', 'sku', 'products_id'])
                ->where('products_id', $productModel->getId())
                ->where('apps_id', $this->receiver->app->getId())
                ->orderBy('id')
                ->limit(self::RELATED_VARIANTS_RESPONSE_LIMIT)
                ->get();

            $variantData['translation'] = [
                'name' => $variant->getTranslation('name', 'es'),
                'description' => $variant->getTranslation('description', 'es'),
            ];

            $variantData['customization_options'] = $product['customization_options'] ?? [];
            $variantData['product_information'] = $customDict['product_information'] ?? [];
            $variantData['feature_bullets'] = $customDict['feature_bullets'] ?? [];

            return [
                'price' => $mappedProduct['price'],
                'discounted_price' => $mappedProduct['discountPrice'] ?? null,
                'variant' => $variantData,
                'variants' => $variants,
                'variants_total' => Variants::query()
                    ->where('products_id', $productModel->getId())
                    ->where('apps_id', $this->receiver->app->getId())
                    ->count(),
            ];
        } catch (UniqueConstraintViolationException $e) {
        } catch (ValidationException $e) {
            if (! str_contains($e->getMessage(), 'already been taken')) {
                report($e);
            }
        } catch (Throwable $e) {
            report($e);
        }

        return [];
    }
}
