<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Models;

use Baka\Casts\Json;
use Baka\Traits\UuidTrait;
use Dyrynda\Database\Support\CascadeSoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Kanvas\Souk\Models\BaseModel;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierPricing;
use Kanvas\Souk\Shipping\Tiers\Enums\ShippingTierPricingModeEnum;
use Override;

/**
 * @property int $id
 * @property string $uuid
 * @property int $apps_id
 * @property int $companies_id
 * @property int $users_id
 * @property int $shipping_tiers_id
 * @property array $services
 * @property string $pricing_mode
 * @property string|null $markup_percent
 * @property string|null $markup_amount
 * @property string|null $markup_currency
 * @property string $reference_weight
 * @property bool $is_default
 * @property bool $is_deleted
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ShippingTierOffer extends BaseModel
{
    use CascadeSoftDeletes;
    use UuidTrait;

    protected $table = 'shipping_tier_offers';

    protected $cascadeDeletes = ['destinations', 'prices'];

    protected $guarded = [];

    #[Override]
    protected function casts(): array
    {
        return [
            'services' => Json::class,
            'is_default' => 'boolean',
            'markup_percent' => 'decimal:3',
            'markup_amount' => 'decimal:3',
            'reference_weight' => 'decimal:3',
        ];
    }

    public function tier(): BelongsTo
    {
        return $this->belongsTo(ShippingTier::class, 'shipping_tiers_id');
    }

    public function destinations(): HasMany
    {
        return $this->hasMany(ShippingTierOfferDestination::class, 'shipping_tier_offers_id');
    }

    public function prices(): HasMany
    {
        return $this->hasMany(ShippingTierOfferPrice::class, 'shipping_tier_offers_id');
    }

    public function pricing(): ShippingTierPricing
    {
        return new ShippingTierPricing(
            mode: ShippingTierPricingModeEnum::from($this->pricing_mode),
            markupPercent: $this->markup_percent === null ? null : (float) $this->markup_percent,
            markupAmount: $this->markup_amount === null ? null : (float) $this->markup_amount,
            markupCurrency: $this->markup_currency,
            fixedPrices: $this->prices
                ->mapWithKeys(fn (ShippingTierOfferPrice $price): array => [
                    strtoupper($price->currency) => (float) $price->amount,
                ])
                ->all(),
        );
    }
}
