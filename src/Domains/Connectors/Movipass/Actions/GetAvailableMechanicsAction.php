<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Movipass\Actions;

use Baka\Contracts\AppInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Kanvas\Connectors\Movipass\Enums\CustomFieldEnum;
use Kanvas\Connectors\Movipass\Enums\MechanicAvailabilityEnum;
use Kanvas\Users\Models\Users;

class GetAvailableMechanicsAction
{
    public function __construct(
        protected readonly AppInterface $app,
        protected readonly array $excludeIds = [],
    ) {
    }

    public function execute(): Collection
    {
        return Users::query()
        ->select('users.*')
        ->join('user_config', 'user_config.users_id', '=', 'users.id')
        ->where('user_config.name', CustomFieldEnum::MECHANIC_AVAILABILITY->value)
        ->where('user_config.value', MechanicAvailabilityEnum::ACTIVO->value)
        ->where('users.is_deleted', 0)
        // Availability is stored per user, not per app: without this a mechanic of another app is offered
        // the order and never sees it.
        ->whereExists(
            fn ($q) => $q->select(DB::raw(1))
                ->from('users_associated_apps')
                ->whereColumn('users_associated_apps.users_id', 'users.id')
                ->where('users_associated_apps.apps_id', $this->app->getId())
                ->where('users_associated_apps.is_deleted', 0)
        )
        ->when(
            $this->excludeIds !== [],
            fn ($q) => $q->whereNotIn('users.id', $this->excludeIds)
        )
        ->get();
    }
}
