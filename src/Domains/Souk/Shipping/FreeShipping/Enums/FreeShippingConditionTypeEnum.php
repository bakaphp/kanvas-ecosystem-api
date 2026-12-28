<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\Enums;

use Kanvas\Inventory\Categories\Models\Categories;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Regions\Models\Regions;
use Kanvas\Social\Tags\Models\Tag;

enum FreeShippingConditionTypeEnum: string
{
    case PRODUCT = 'product';
    case CATEGORY = 'category';
    case COLLECTION = 'collection';
    case REGION = 'region';
    case COUNTRY = 'country';
    case MIN_SUBTOTAL = 'min_subtotal';
    case MAX_SUBTOTAL = 'max_subtotal';
    case MIN_ITEM_PRICE = 'min_item_price';

    public function isAmount(): bool
    {
        return in_array($this, [self::MIN_SUBTOTAL, self::MAX_SUBTOTAL, self::MIN_ITEM_PRICE], true);
    }

    public function isEntityTarget(): bool
    {
        return $this->targetModel() !== null;
    }

    public function targetModel(): ?string
    {
        return match ($this) {
            self::PRODUCT => Products::class,
            self::CATEGORY => Categories::class,
            self::COLLECTION => Tag::class,
            self::REGION => Regions::class,
            default => null,
        };
    }
}
