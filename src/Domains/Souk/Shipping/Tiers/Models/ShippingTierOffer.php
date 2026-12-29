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
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingMarginState;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierPricing;
use Kanvas\Souk\Shipping\Tiers\Enums\ShippingMarginSourceEnum;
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
 * @property string|null $min_margin
 * @property string|null $min_margin_currency
 * @property array|null $reference_destination
 * @property array|null $quote_margin_state
 * @property array|null $booking_margin_state
 * @property bool $has_margin_alert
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

    protected $attributes = [
        'is_deleted' => 0,
        'has_margin_alert' => false,
    ];

    #[Override]
    protected function casts(): array
    {
        return [
            'services' => Json::class,
            'is_default' => 'boolean',
            'markup_percent' => 'decimal:3',
            'markup_amount' => 'decimal:3',
            'reference_weight' => 'decimal:3',
            'min_margin' => 'decimal:3',
            'reference_destination' => Json::class,
            'quote_margin_state' => Json::class,
            'booking_margin_state' => Json::class,
            'has_margin_alert' => 'boolean',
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

    public function marginState(ShippingMarginSourceEnum $source): ShippingMarginState
    {
        return ShippingMarginState::fromArray($this->getAttribute($source->stateColumn()));
    }

    public function setMarginState(ShippingMarginSourceEnum $source, ShippingMarginState $state): void
    {
        $this->setAttribute($source->stateColumn(), $state->toArray());

        $this->has_margin_alert = array_any(
            ShippingMarginSourceEnum::cases(),
            fn (ShippingMarginSourceEnum $case): bool => $this->marginState($case)->isOpen()
        );
    }

    public function resetMarginTracking(): void
    {
        $this->quote_margin_state = null;
        $this->booking_margin_state = null;
        $this->has_margin_alert = false;
    }

    public function marginFingerprint(): array
    {
        return [
            'services' => $this->services,
            'pricing_mode' => $this->pricing_mode,
            'markup_percent' => $this->markup_percent,
            'markup_amount' => $this->markup_amount,
            'markup_currency' => $this->markup_currency,
            'reference_weight' => $this->reference_weight,
            'min_margin' => $this->min_margin,
            'min_margin_currency' => $this->min_margin_currency,
            'reference_destination' => $this->reference_destination,
            'prices' => $this->prices()->get()->pluck('amount', 'currency')->sortKeys()->all(),
        ];
    }

    public function destinationLabel(): string
    {
        return $this->is_default
            ? 'any other destination'
            : $this->destinations
                ->map(fn (ShippingTierOfferDestination $destination): string => $destination->destinationKey())
                ->implode(', ');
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
