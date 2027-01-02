<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Models;

use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kanvas\Souk\Models\BaseModel;
use Override;

/**
 * @property int $id
 * @property string $uuid
 * @property int $apps_id
 * @property int $companies_id
 * @property int $users_id
 * @property int $shipping_tier_offers_id
 * @property string $currency
 * @property string $amount
 * @property bool $is_deleted
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ShippingTierOfferPrice extends BaseModel
{
    use UuidTrait;

    protected $table = 'shipping_tier_offer_prices';

    protected array $nervousSystemEventTypes = [];

    protected $guarded = [];

    #[Override]
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:3',
        ];
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(ShippingTierOffer::class, 'shipping_tier_offers_id');
    }
}
