<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Models;

use Baka\Traits\UuidTrait;
use Dyrynda\Database\Support\CascadeSoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Models\BaseModel;
use Override;

/**
 * @property int $id
 * @property string $uuid
 * @property int $apps_id
 * @property int $companies_id
 * @property int $users_id
 * @property string $code
 * @property string $name
 * @property int $position
 * @property bool $is_active
 * @property bool $is_deleted
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ShippingTier extends BaseModel
{
    use CascadeSoftDeletes;
    use UuidTrait;

    protected $table = 'shipping_tiers';

    protected $cascadeDeletes = ['offers'];

    protected $guarded = [];

    #[Override]
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function offers(): HasMany
    {
        return $this->hasMany(ShippingTierOffer::class, 'shipping_tiers_id');
    }

    public static function lockOrFail(int $id): self
    {
        return self::query()->whereKey($id)->lockForUpdate()->first()
            ?? throw new ValidationException('This shipping tier no longer exists');
    }

    public static function companyShipsByTier(int $appsId, int $companiesId): bool
    {
        return self::query()
            ->fromApp($appsId)
            ->fromCompany($companiesId)
            ->notDeleted()
            ->where('is_active', 1)
            ->whereHas('offers', fn ($query) => $query->notDeleted())
            ->exists();
    }

    public static function findByCode(int $appsId, int $companiesId, string $code): ?self
    {
        return self::query()
            ->fromApp($appsId)
            ->fromCompany($companiesId)
            ->notDeleted()
            ->where('code', $code)
            ->first();
    }
}
