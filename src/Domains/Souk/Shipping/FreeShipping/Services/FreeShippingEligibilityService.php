<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\Services;

use Baka\Traits\ScalarCoercionTrait;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\Products\Models\ProductsAttributes;
use Kanvas\Inventory\Products\Models\ProductsCategories;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Social\Tags\Models\TagEntity;

class FreeShippingEligibilityService
{
    use ScalarCoercionTrait;

    public const string ATTRIBUTE_SLUG = 'free-shipping-eligible';

    public function __construct(
        protected array $variants,
    ) {
    }

    public function eligibilityByVariant(): array
    {
        $ineligibleProducts = $this->ineligibleProductIds($this->productIds());
        $eligibility = [];

        foreach ($this->variants as $variant) {
            $eligibility[$variant->getId()] = ! in_array((int) $variant->products_id, $ineligibleProducts, true);
        }

        return $eligibility;
    }

    public function categoryIdsByProduct(): array
    {
        $productIds = $this->productIds();

        if ($productIds === []) {
            return [];
        }

        return ProductsCategories::query()
            ->whereIn('products_id', $productIds)
            ->notDeleted()
            ->get(['products_id', 'categories_id'])
            ->groupBy('products_id')
            ->map(fn ($rows): array => $rows->pluck('categories_id')->map(fn ($id): int => (int) $id)->all())
            ->all();
    }

    public function tagIdsByProduct(): array
    {
        $productIds = $this->productIds();

        if ($productIds === []) {
            return [];
        }

        return TagEntity::query()
            ->where('taggable_type', new Products()->getMorphClass())
            ->whereIn('entity_id', $productIds)
            ->where('is_deleted', 0)
            ->get(['entity_id', 'tags_id'])
            ->groupBy('entity_id')
            ->map(fn ($rows): array => $rows->pluck('tags_id')->map(fn ($id): int => (int) $id)->all())
            ->all();
    }

    private function productIds(): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn (Variants $variant): int => (int) $variant->products_id,
            $this->variants
        ))));
    }

    private function ineligibleProductIds(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return ProductsAttributes::query()
            ->whereIn('products_id', $productIds)
            ->whereHas('attribute', fn ($query) => $query->where('slug', self::ATTRIBUTE_SLUG))
            ->get()
            ->filter(fn (ProductsAttributes $row): bool => $this->isFalse($row->getRawOriginal('value')))
            ->map(fn (ProductsAttributes $row): int => (int) $row->products_id)
            ->values()
            ->all();
    }

    private function isFalse(mixed $raw): bool
    {
        $value = is_string($raw) ? json_decode($raw, true) ?? $raw : $raw;

        if (is_array($value)) {
            $value = $value['en'] ?? reset($value);
        }

        return self::nullableBool($value) === false;
    }
}
