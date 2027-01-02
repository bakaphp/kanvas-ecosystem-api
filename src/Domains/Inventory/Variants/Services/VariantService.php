<?php

declare(strict_types=1);

namespace Kanvas\Inventory\Variants\Services;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Baka\Users\Contracts\UserInterface;
use Kanvas\Inventory\Attributes\Enums\ConfigEnum as AttributeConfigEnum;
use Kanvas\Inventory\Channels\Models\Channels;
use Kanvas\Inventory\Channels\Repositories\ChannelRepository;
use Kanvas\Inventory\Products\DataTransferObject\Product as ProductDto;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\Status\Models\Status;
use Kanvas\Inventory\Status\Repositories\StatusRepository;
use Kanvas\Inventory\Variants\Actions\AddToWarehouseAction as AddToWarehouse;
use Kanvas\Inventory\Variants\Actions\AddVariantToChannelAction;
use Kanvas\Inventory\Variants\Actions\CreateVariantsAction;
use Kanvas\Inventory\Variants\Actions\UpdateToChannelAction;
use Kanvas\Inventory\Variants\Actions\UpdateToWarehouseAction;
use Kanvas\Inventory\Variants\Actions\UpdateVariantsAction;
use Kanvas\Inventory\Variants\DataTransferObject\VariantChannel as VariantChannelDto;
use Kanvas\Inventory\Variants\DataTransferObject\Variants as VariantsDto;
use Kanvas\Inventory\Variants\DataTransferObject\VariantsWarehouses;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Inventory\Variants\Models\VariantsChannels;
use Kanvas\Inventory\Variants\Models\VariantsWarehouses as ModelsVariantsWarehouses;
use Kanvas\Inventory\Warehouses\Models\Warehouses;
use Kanvas\Inventory\Warehouses\Repositories\WarehouseRepository;
use Kanvas\Inventory\Warehouses\Services\WarehouseService;
use Kanvas\Social\Tags\Models\Tag;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Throwable;

class VariantService
{
    /**
     * Create a new product variants.
     */
    public static function createVariantsFromArray(
        Products $product,
        array $variants,
        UserInterface $user,
        bool $runWorkflow = true
    ): array {
        if (! $runWorkflow) {
            $product->disableWorkflows();
        }

        $variantsData = [];

        foreach ($variants as $variant) {
            /**
             * @todo file upload mapper set type
             */
            if (empty($variant['files'])) {
                $variant['files'] = [];
            }

            $variantDto = VariantsDto::from([
                'product' => $product,
                'products_id' => $product->getId(),
                ...$variant,
            ]);

            $existVariantUpdate = Variants::fromCompany($product->company)->fromApp($product->app)->where('sku', $variantDto->sku);

            if (! $existVariantUpdate->exists()) {
                $variantModel = (new CreateVariantsAction($variantDto, $user))->disableWorkflow()->execute();
            } else {
                $variantModel = (new UpdateVariantsAction($existVariantUpdate->first(), $variantDto, $user))->disableWorkflow()->execute();
            }

            $company = $variantDto->product->company;

            if (isset($variant['custom_fields']) && ! empty($variant['custom_fields'])) {
                $variantModel->setAllCustomFields($variant['custom_fields']);
            }
            $attributes = $product->app->get(AttributeConfigEnum::DEFAULT_VARIANT_ATTRIBUTE->value);
            $attributes = $attributes && is_array($attributes) ? $attributes : [];
            if (isset($variant['attributes'])) {
                $attributes = array_merge($attributes, $variant['attributes']); // to do: refactor for default attributes variant
                $variantModel->addAttributes($user, $attributes);
            }

            $variantTags = Tag::normalizeNames($variant['tags'] ?? []);
            if ($variantTags !== []) {
                $variantModel->syncTags($variantTags);

                // Attaching tags doesn't touch the variant row, so Scout's save
                // hook never fires — re-index by hand or the tags never reach
                // the variant document.
                if ($variantModel->shouldBeSearchable()) {
                    $variantModel->searchable();
                }
            }

            if (isset($variant['status']['id'])) {
                $status = StatusRepository::getById(
                    (int) $variant['status']['id'],
                    $company
                );
                $variantModel->setStatus($status);
            }

            if (! empty($variantDto->files)) {
                $variantModel->overWriteFiles($variantDto->files, $product->app, true);
            }

            if (! empty($variant['keep_stored_stock'])) {
                $variant = self::fillFromStoredStock($variantModel, $variant, Warehouses::getDefault($company, $product->app));
            }

            if (isset($variant['warehouses'])) {
                foreach ($variant['warehouses'] as $warehouseData) {
                    $warehouse = WarehouseRepository::getById((int) $warehouseData['id'], $company, $product->app);
                    WarehouseService::addToWarehouses(
                        $variantModel,
                        $warehouse,
                        $company,
                        $warehouseData
                    );
                }
            } else {
                $warehouse = Warehouses::getDefault($company, $product->app);
                $variantWarehouseInfo = array_filter([
                    'price' => $variant['price'] ?? null,
                    'quantity' => $variant['quantity'] ?? null,
                    'max_capacity' => $variant['max_capacity'] ?? null,
                ], fn ($v) => $v !== null);

                WarehouseService::addToWarehouses(
                    $variantModel,
                    $warehouse,
                    $company,
                    $variantWarehouseInfo
                );
            }
            if (isset($variant['channels'])) {
                foreach ($variant['channels'] as $variantChannel) {
                    if (isset($variantChannel['warehouses_id'])) {
                        $warehouse = WarehouseRepository::getById(
                            (int) $variantChannel['warehouses_id'],
                            $company,
                            $product->app
                        );
                    } else {
                        $warehouse = Warehouses::getDefault($company, $product->app);
                    }
                    $channel = ChannelRepository::getByIdOrGlobal(
                        (int) $variantChannel['channels_id'],
                        $company,
                        $product->app
                    );
                    $variantChannelDto = VariantChannelDto::from($variantChannel);
                    self::addVariantChannel(
                        $variantModel,
                        $warehouse,
                        $channel,
                        $variantChannelDto
                    );
                }
            }

            $variantsData[] = $variantModel;
        }

        if ($product->shouldBeSearchable()) {
            $product->searchable();
        }

        $product->fireWorkflow(WorkflowEnum::UPDATED->value, true);

        return $variantsData;
    }

    private static function fillFromStoredStock(
        Variants $variantModel,
        array $variant,
        Warehouses $defaultWarehouse
    ): array {
        $stored = $variantModel->variantWarehouses()->get()->keyBy('warehouses_id');
        $fill = fn (array $stock, int $warehouseId): array => $stock + ($stored->get($warehouseId)?->only(['quantity', 'price']) ?? []);

        if (isset($variant['warehouses'])) {
            $variant['warehouses'] = array_map(
                fn (array $warehouse): array => $fill($warehouse, (int) $warehouse['id']),
                $variant['warehouses']
            );
        } else {
            $variant = $fill($variant, $defaultWarehouse->getId());
        }

        foreach ($variant['channels'] ?? [] as $key => $channel) {
            $variant['channels'][$key]['price'] ??= $variantModel->variantChannels()
                ->where('channels_id', $channel['channels_id'])
                ->where('warehouses_id', $channel['warehouses_id'] ?? $defaultWarehouse->getId())
                ->value('price');
        }

        return $variant;
    }

    /**
     * Create a default variant from the product alone.
     */
    public static function createDefaultVariant(Products $product, UserInterface $user, ?ProductDto $productDto = null): Variants
    {
        $variant = [
            'name' => $product->name,
            'description' => $product->description,
            'sku' => $productDto->sku ?? Str::slug($product->name),
        ];

        $variantDto = VariantsDto::from([
            'product' => $product,
            'products_id' => $product->getId(),
            ...$variant,
        ]);
        $variantModel = (new CreateVariantsAction($variantDto, $user))->execute();

        $company = $variantDto->product->company;

        $warehouse = Warehouses::getDefault($company, $product->app);

        $warehouseId = $productDto?->warehouses[0] ?? null;

        if ($warehouseId !== null) {
            try {
                $warehouse = Warehouses::getByIdFromCompanyApp(
                    (int) $warehouseId,
                    $company,
                    $product->app
                );
            } catch (Throwable $e) {
            }
        }

        if (isset($variant['warehouse']['status'])) {
            $variant['warehouse']['status_id'] = StatusRepository::getById(
                (int) $variant['warehouse']['status']['id'],
                $company
            )->getId();
        } else {
            $variant['warehouse']['status_id'] = Status::getDefault($company, $product->app)->getId();
        }

        if (! empty($productDto->warehouses) && isset($productDto->warehouses[0]['quantity']) && isset($productDto->warehouses[0]['price'])) {
            $variant['warehouse']['quantity'] = $productDto->warehouses[0]['quantity'];
            $variant['warehouse']['price'] = $productDto->warehouses[0]['price'];
        }

        $variantWarehouses = VariantsWarehouses::viaRequest($variantModel, $warehouse, $variant['warehouse'] ?? []);

        (new AddToWarehouse($variantModel, $warehouse, $variantWarehouses))->execute();

        return $variantModel;
    }

    /**
     * Update data of variant in a warehouse.
     */
    public static function updateWarehouseVariant(Variants $variant, Warehouses $warehouse, array $data): Variants
    {
        if (isset($data['status'])) {
            $data['status_id'] = StatusRepository::getById(
                (int) $data['status']['id'],
                $variant->product->company
            )->getId();
        } else {
            $data['status_id'] = Status::getDefault($variant->product->company)->getId();
        }

        $variantWarehousesDto = VariantsWarehouses::viaRequest($variant, $warehouse, $data);

        return (
            new UpdateToWarehouseAction(
                $variantWarehousesDto
            ))->execute();
    }

    /**
     * Update data of variant in a channel.
     */
    public static function updateVariantChannel(VariantsChannels $variantChannel, array $data): VariantsChannels
    {
        $variantChannelDto = VariantChannelDto::from($data);

        return (
            new UpdateToChannelAction(
                $variantChannel,
                $variantChannelDto
            ))->execute();
    }

    /**
     * Add variants to channels.
     */
    public static function addVariantChannel(
        Variants $variant,
        Warehouses $warehouse,
        Channels $channel,
        VariantChannelDto $variantChannelDto
    ): VariantsChannels {
        $variantWarehouses = ModelsVariantsWarehouses::where('products_variants_id', $variant->getId())
        ->where('warehouses_id', $warehouse->getId())
        ->firstOrFail();

        return (
            new AddVariantToChannelAction(
                $variantWarehouses,
                $channel,
                $variantChannelDto
            ))->execute();
    }

    public static function compareInventory(AppInterface $app, CompanyInterface $company, array $barcodeList): array
    {
        $chunks = array_chunk($barcodeList, 50);
        $missingVariants = [];

        foreach ($chunks as $chunk) {
            $foundVariants = Variants::query()
            ->where(
                fn ($query) => $query
                ->whereIn('barcode', $chunk)
                ->orWhereIn('ean', $chunk)
            )
            // ->where('companies_id', $company->id)
            // ->where('apps_id', $app->id)
            ->pluck('barcode')
            ->toArray();

            $missingVariants = [
                ...$missingVariants,
                ...array_values(array_diff($chunk, $foundVariants)),
            ];
        }

        return $missingVariants;
    }

    public static function updateVariantBySku(AppInterface $app, CompanyInterface $company, array $productSkus): array
    {
        $missingSkus = [];
        $changedBarcodes = [];

        foreach ($productSkus as $variantData) {
            $variant = Variants::query()
            ->where([
                'sku' => $variantData['sku'],
                'companies_id' => $company->id,
                'apps_id' => $app->id,
            ])
            ->first();

            if ($variant) {
                $variant->barcode = $variantData['barcode'];
                $variant->save();

                $changedBarcodes[] = $variantData['barcode'];
            } else {
                $missingSkus[] = $variantData['sku'];
            }
        }

        return [
            'missing_skus' => $missingSkus,
            'changed_barcodes' => $changedBarcodes,
        ];
    }
}
