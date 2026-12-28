<?php

declare(strict_types=1);

namespace Kanvas\Inventory\Products\Repositories;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Traits\SearchableTrait;
use Baka\Users\Contracts\UserInterface;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Kanvas\Inventory\Products\Models\Products;
use Override;

class ProductsRepository
{
    use SearchableTrait;

    #[Override]
    public static function getModel(): Model
    {
        return new Products();
    }

    public static function getByIdForWrite(
        int $id,
        CompanyInterface $company,
        UserInterface $user,
        ?AppInterface $app = null
    ): Products {
        /** @var Products $product */
        $product = self::getById($id, $company, $app);

        if (! $product->isWritableBy($user)) {
            throw new AuthorizationException('You are not allowed to modify this product');
        }

        return $product;
    }

    public static function getBySourceKey(string $key, string $id): Products
    {
        $key = $key . '_id';

        return Products::getByCustomField($key, $id);
    }

    public static function getProductsWithPassedEndDate(AppInterface $app, CompanyInterface $company): Builder
    {
        return Products::from('products as p')
            ->withoutGlobalScopes()  // Disable global scopes
            ->join('products_attributes as pa', 'p.id', '=', 'pa.products_id')
            ->join('attributes as a', 'pa.attributes_id', '=', 'a.id')
            ->select('p.*')
            ->where('a.slug', '=', 'end-date')
            ->where('pa.value', '<=', Carbon::now())
            //->where('p.is_published', '=', 1)
            ->where('p.is_deleted', '=', 0)
            ->where('p.companies_id', '=', $company->getId())
            ->where('p.apps_id', '=', $app->getId());
    }

    public static function getProductWithUnPassedEndDate(AppInterface $app, CompanyInterface $company): Builder
    {
        return Products::from('products as p')
            ->withoutGlobalScopes()  // Disable global scopes
            ->join('products_attributes as pa', 'p.id', '=', 'pa.products_id')
            ->join('attributes as a', 'pa.attributes_id', '=', 'a.id')
            ->select('p.*')
            ->where('a.slug', '=', 'end-date')
            ->where('pa.value', '>', Carbon::now())
            ->where('p.is_published', '=', 1)
            ->where('p.is_deleted', '=', 0)
            ->where('p.companies_id', '=', $company->getId())
            ->where('p.apps_id', '=', $app->getId());
    }

    public static function existsByAttributeValue(
        AppInterface $app,
        CompanyInterface $company,
        string $attributeSlug,
        string $value,
        ?int $userId = null
    ): bool {
        $query = Products::from('products as p')
            ->withoutGlobalScopes()
            ->join('products_attributes as pa', 'p.id', '=', 'pa.products_id')
            ->join('attributes as a', 'pa.attributes_id', '=', 'a.id')
            ->where('a.slug', '=', $attributeSlug)
            ->whereRaw('JSON_UNQUOTE(JSON_EXTRACT(pa.value, \'$.en\')) = ?', [$value])
            ->where('p.companies_id', '=', $company->getId())
            ->where('p.apps_id', '=', $app->getId())
            ->where('p.is_deleted', '=', 0);

        if ($userId !== null) {
            $query->where('p.users_id', '=', $userId);
        }

        return $query->exists();
    }

    /**
     * A tag identifies a single physical device across the whole app, so this is scoped
     * to the app and not to a company — the owning product may live in the user's own
     * company or in a corporate one.
     */
    public static function findByAttributeValueInApp(
        AppInterface $app,
        string $attributeSlug,
        string $value,
    ): ?Products {
        return Products::from('products as p')
            ->withoutGlobalScopes()
            ->join('products_attributes as pa', 'p.id', '=', 'pa.products_id')
            ->join('attributes as a', 'pa.attributes_id', '=', 'a.id')
            // Without this the joined tables' columns bleed into the model and attributes.id
            // overwrites products.id, hydrating a Products with the wrong key.
            ->select('p.*')
            ->where('a.slug', '=', $attributeSlug)
            // Legacy rows store pa.value as a raw string (not JSON-wrapped); JSON_EXTRACT throws on those.
            ->whereRaw(
                'CASE WHEN JSON_VALID(pa.value) = 1
                      THEN JSON_UNQUOTE(JSON_EXTRACT(pa.value, \'$.en\'))
                      ELSE pa.value
                 END = ?',
                [$value]
            )
            ->where('p.apps_id', '=', $app->getId())
            ->where('p.is_deleted', '=', 0)
            ->orderBy('p.id')
            ->first();
    }

    public static function existsByAttributeValueInCompanies(
        AppInterface $app,
        iterable $companyIds,
        string $attributeSlug,
        string $value,
    ): bool {
        $companyIds = collect($companyIds)->filter()->unique()->values();

        if ($companyIds->isEmpty()) {
            return false;
        }

        return Products::from('products as p')
            ->withoutGlobalScopes()
            ->join('products_attributes as pa', 'p.id', '=', 'pa.products_id')
            ->join('attributes as a', 'pa.attributes_id', '=', 'a.id')
            ->where('a.slug', '=', $attributeSlug)
            // Legacy rows store pa.value as a raw string (not JSON-wrapped); JSON_EXTRACT throws on those.
            ->whereRaw(
                'CASE WHEN JSON_VALID(pa.value) = 1
                      THEN JSON_UNQUOTE(JSON_EXTRACT(pa.value, \'$.en\'))
                      ELSE pa.value
                 END = ?',
                [$value]
            )
            ->whereIn('p.companies_id', $companyIds)
            ->where('p.apps_id', '=', $app->getId())
            ->where('p.is_deleted', '=', 0)
            ->exists();
    }

    public static function getLowStockProducts(
        AppInterface $app,
        CompanyInterface $company,
        int $lowStockThreshold = 200,
        ?array $productTypeId = null
    ): Builder {
        $query = Products::from('products as p')
            ->withoutGlobalScopes() // Disable global scopes
            ->join('products_variants as v', 'p.id', '=', 'v.products_id')
            ->join('products_variants_warehouses as pvw', 'v.id', '=', 'pvw.products_variants_id')
            ->join('warehouses as w', 'pvw.warehouses_id', '=', 'w.id')
            ->select([
                'p.id as product_id',
                'p.name as product_name',
                'p.slug as product_slug',
                DB::raw('SUM(pvw.quantity) as total_stock_quantity'),
                DB::raw("GROUP_CONCAT(
                    CONCAT(v.name, ' (SKU: ', v.sku, ') - Qty: ', pvw.quantity) 
                    SEPARATOR ' | '
                ) as variants_breakdown"),
                DB::raw("GROUP_CONCAT(DISTINCT w.name SEPARATOR ', ') as warehouses"),
            ])
            ->where('p.is_deleted', '=', 0)
            ->where('v.is_deleted', '=', 0)
            ->where('pvw.is_deleted', '=', 0)
            ->where('w.is_deleted', '=', 0)
            ->where('p.is_published', '=', 1)
            ->where('v.is_published', '=', 1)
            ->where('p.companies_id', '=', $company->getId())
            ->where('p.apps_id', '=', $app->getId())
            ->groupBy(['p.id', 'p.name', 'p.slug'])
            ->havingRaw('total_stock_quantity < ?', [$lowStockThreshold])
            ->orderBy('total_stock_quantity', 'asc');

        // Add product type filter if provided
        if ($productTypeId !== null) {
            $query->whereIn('p.products_types_id', $productTypeId);
        }

        return $query;
    }
}
