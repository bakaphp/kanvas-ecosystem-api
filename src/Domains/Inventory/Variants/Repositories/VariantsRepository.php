<?php

declare(strict_types=1);

namespace Kanvas\Inventory\Variants\Repositories;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Traits\SearchableTrait;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Inventory\ProductsTypes\Models\ProductsTypes;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Inventory\Warehouses\Models\Warehouses;
use Override;

class VariantsRepository
{
    use SearchableTrait;

    #[Override]
    public static function getModel(): Variants
    {
        return new Variants();
    }

    public static function getByIdForWrite(
        int $id,
        CompanyInterface $company,
        UserInterface $user,
        ?AppInterface $app = null
    ): Variants {
        /** @var Variants $variant */
        $variant = self::getById($id, $company, $app);

        if (! $variant->product->isWritableBy($user)) {
            throw new AuthorizationException('You are not allowed to modify this product');
        }

        return $variant;
    }

    public static function getAvailableVariant(ProductsTypes $productType, Warehouses $warehouse): Variants
    {
        $productTypeId = $productType->getId();
        $warehouseId = $warehouse->getId();
        $appId = $productType->apps_id;
        $companyId = $productType->companies_id;

        $variant = Variants::query()
            ->fromApp($productType->app)
            ->fromCompany($productType->company)
            ->where('is_deleted', 0) // Ensure variant is not deleted
            ->whereHas('product', function ($query) use ($productTypeId, $appId, $companyId) {
                $query->where('products_types_id', $productTypeId)
                      ->where('apps_id', $appId)
                      ->where('companies_id', $companyId)
                      ->where('is_deleted', 0)
                      ->where('is_published', 1);
            })
            ->whereHas('variantWarehouses', function ($query) use ($warehouseId) {
                $query->where('warehouses_id', $warehouseId)
                      ->where('is_deleted', 0)
                      ->where('quantity', '>', 0); // Ensure stock is available
            })
            ->first();

        if (! $variant) {
            throw new ModelNotFoundException('No variant available found for product type ' . $productType->name);
        }

        return $variant;
    }
}
