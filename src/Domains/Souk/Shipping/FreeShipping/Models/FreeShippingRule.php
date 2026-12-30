<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\Models;

use Baka\Casts\Json;
use Baka\Traits\UuidTrait;
use Dyrynda\Database\Support\CascadeSoftDeletes;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Kanvas\Souk\Models\BaseModel;
use Kanvas\Souk\Shipping\FreeShipping\Observers\FreeShippingRulesCacheObserver;
use Override;

/**
 * @property int $id
 * @property string $uuid
 * @property int $apps_id
 * @property int $companies_id
 * @property int $users_id
 * @property string $name
 * @property bool $is_active
 * @property string $mixed_cart
 * @property array $services
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property bool $is_deleted
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[ObservedBy(FreeShippingRulesCacheObserver::class)]
class FreeShippingRule extends BaseModel
{
    use CascadeSoftDeletes;
    use UuidTrait;

    protected $table = 'free_shipping_rules';

    protected $cascadeDeletes = ['conditions'];

    protected $guarded = [];

    #[Override]
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'services' => Json::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    public function conditions(): HasMany
    {
        return $this->hasMany(FreeShippingRuleCondition::class, 'free_shipping_rules_id');
    }

    public function scopeWithCompany(Builder $query): Builder
    {
        return $query->with('company');
    }

    public function startsAtInCompanyTimezone(): ?Carbon
    {
        return $this->starts_at?->setTimezone($this->company->getTimezoneOrUtc());
    }

    public function endsAtInCompanyTimezone(): ?Carbon
    {
        return $this->ends_at?->setTimezone($this->company->getTimezoneOrUtc());
    }

    public function snapshot(): array
    {
        return [
            'id' => (int) $this->getId(),
            'name' => $this->name,
            'mixed_cart' => $this->mixed_cart,
            'services' => $this->services,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            'conditions' => $this->conditions->map(fn (FreeShippingRuleCondition $condition): array => [
                'type' => $condition->type,
                'operator' => $condition->operator,
                'value' => $condition->value,
                'amount' => $condition->amount === null ? null : (float) $condition->amount,
                'currency' => $condition->currency,
            ])->all(),
        ];
    }
}
