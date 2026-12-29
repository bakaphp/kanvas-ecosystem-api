<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\Models;

use Baka\Traits\NoAppRelationshipTrait;
use Baka\Traits\NoCompanyRelationshipTrait;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kanvas\Souk\Models\BaseModel;
use Kanvas\Souk\Shipping\FreeShipping\Observers\FreeShippingRulesCacheObserver;
use Override;

/**
 * @property int $id
 * @property int $free_shipping_rules_id
 * @property string $type
 * @property string $operator
 * @property string|null $value
 * @property string|null $amount
 * @property string|null $currency
 * @property bool $is_deleted
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[ObservedBy(FreeShippingRulesCacheObserver::class)]
class FreeShippingRuleCondition extends BaseModel
{
    use NoAppRelationshipTrait;
    use NoCompanyRelationshipTrait;

    protected $table = 'free_shipping_rule_conditions';

    protected array $nervousSystemEventTypes = [];

    protected $guarded = [];

    #[Override]
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:3',
        ];
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(FreeShippingRule::class, 'free_shipping_rules_id')->withTrashed();
    }
}
