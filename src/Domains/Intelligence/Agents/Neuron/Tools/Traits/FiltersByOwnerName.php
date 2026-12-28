<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Traits;

use Illuminate\Database\Eloquent\Builder;
use Kanvas\Users\Models\Users;

/**
 * Owners are Users on the `ecosystem` connection, so their ids are resolved first: a whereHas() on
 * the owner relation would try to join `users` on the `crm` connection. The ids are not scoped to the
 * company; the record query they feed already is.
 */
trait FiltersByOwnerName
{
    protected function whereOwnerNamed(Builder $query, string $column, string $owner): Builder
    {
        $like = '%' . $owner . '%';

        $ownerIds = Users::query()
            ->where(
                fn (Builder $o): Builder => $o->where('firstname', 'like', $like)
                    ->orWhere('lastname', 'like', $like)
                    ->orWhere('email', 'like', $like),
            )
            ->pluck('id');

        return $query->whereIn($column, $ownerIds);
    }
}
