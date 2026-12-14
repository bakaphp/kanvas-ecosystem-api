<?php

declare(strict_types=1);

namespace Kanvas\TableViews\Models;

use Baka\Casts\Json;
use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Builder;
use Kanvas\Models\BaseModel;
use Kanvas\TableViews\Enums\TableViewVisibilityEnum;
use Kanvas\Users\Models\Users;

class TableView extends BaseModel
{
    use UuidTrait;

    protected $table = 'table_views';
    protected $guarded = [];

    protected $casts = [
        'filters' => Json::class,
        'sort' => Json::class,
        'columns' => Json::class,
        'position' => 'integer',
        'is_locked' => 'boolean',
        'is_deleted' => 'boolean',
    ];

    public static function ofCompany(AppInterface $app, CompanyInterface $company): Builder
    {
        // Ids, not models: given a Companies model, fromCompany() widens to every company under an app key.
        return self::query()
            ->fromApp($app->getId())
            ->fromCompany($company->getId())
            ->notDeleted();
    }

    public static function ofTable(AppInterface $app, CompanyInterface $company, string $entity): Builder
    {
        return self::ofCompany($app, $company)->where('entity', $entity);
    }

    public function isTeamView(): bool
    {
        return $this->visibility === TableViewVisibilityEnum::COMPANY->value;
    }

    public function isCreatedBy(Users $user): bool
    {
        return (int) $this->users_id === (int) $user->getId();
    }

    public function canBeEditedBy(Users $user): bool
    {
        if (! $this->isTeamView()) {
            return $this->isCreatedBy($user);
        }

        if ($user->isAdmin()) {
            return true;
        }

        return ! $this->is_locked && $this->isCreatedBy($user);
    }

    public function canBeLockedBy(Users $user): bool
    {
        return $this->isTeamView() && $user->isAdmin();
    }

    public function scopeVisibleTo(Builder $query, Users $user): Builder
    {
        return $query->where(
            fn (Builder $visible) => $visible
                ->where('visibility', TableViewVisibilityEnum::COMPANY->value)
                ->orWhere('users_id', $user->getId())
        );
    }
}
