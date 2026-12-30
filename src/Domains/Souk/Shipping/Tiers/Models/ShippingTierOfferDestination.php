<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Models;

use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kanvas\Souk\Models\BaseModel;

/**
 * @property int $id
 * @property string $uuid
 * @property int $apps_id
 * @property int $companies_id
 * @property int $users_id
 * @property int $shipping_tier_offers_id
 * @property string $type
 * @property string $value
 * @property bool $is_deleted
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ShippingTierOfferDestination extends BaseModel
{
    use UuidTrait;

    protected $table = 'shipping_tier_offer_destinations';

    protected array $nervousSystemEventTypes = [];

    protected $guarded = [];

    public function offer(): BelongsTo
    {
        return $this->belongsTo(ShippingTierOffer::class, 'shipping_tier_offers_id');
    }

    public function destinationKey(): string
    {
        return $this->type . ':' . $this->value;
    }
}
