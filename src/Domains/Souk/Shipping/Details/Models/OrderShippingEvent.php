<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Details\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;
use Override;

/**
 * @property int $id
 * @property int $order_shipping_details_id
 * @property ShippingStatusEnum $status
 * @property string|null $raw_code
 * @property string|null $description
 * @property string|null $location
 * @property Carbon $occurred_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class OrderShippingEvent extends Model
{
    protected $connection = 'commerce';

    protected $table = 'order_shipping_events';

    protected $guarded = [];

    #[Override]
    protected function casts(): array
    {
        return [
            'status' => ShippingStatusEnum::class,
            'is_mapped' => 'boolean',
            'occurred_at' => 'datetime',
        ];
    }

    public function detail(): BelongsTo
    {
        return $this->belongsTo(OrderShippingDetail::class, 'order_shipping_details_id');
    }
}
