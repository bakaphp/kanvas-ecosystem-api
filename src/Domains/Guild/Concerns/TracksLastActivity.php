<?php

declare(strict_types=1);

namespace Kanvas\Guild\Concerns;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * `last_activity_at` is the last time anything happened on the record: an edit, or a note or message
 * attached to it. `updated_at` can't say that, because a note never touches the row.
 *
 * @property Carbon|null $last_activity_at
 */
trait TracksLastActivity
{
    public static function bootTracksLastActivity(): void
    {
        static::saving(function (Model $model): void {
            if ($model->isDirty()) {
                $model->last_activity_at = Carbon::now();
            }
        });
    }

    public function initializeTracksLastActivity(): void
    {
        $this->mergeCasts(['last_activity_at' => 'datetime']);
    }

    /**
     * Falls back to `updated_at` for a record that has not moved since the column was added, so a
     * "longest without activity" sort still means that.
     */
    public function scopeOrderByLastActivity(Builder $query, string $direction = 'desc'): Builder
    {
        return $query->orderByRaw(sprintf(
            'COALESCE(%s, %s) %s',
            $query->qualifyColumn('last_activity_at'),
            $query->qualifyColumn('updated_at'),
            $direction === 'asc' ? 'asc' : 'desc',
        ));
    }

    /**
     * Through the base query builder, so a note neither moves `updated_at` nor fires the model's
     * observers (cache clears, CRM pushes). Forward-only, so a late queued listener can't pull a
     * newer value back; and only a record of the message's own company moves.
     */
    public static function recordActivity(
        int $id,
        int $appsId,
        int $companiesId,
        CarbonInterface $at
    ): void {
        static::query()
            ->toBase()
            ->where('id', $id)
            ->where('apps_id', $appsId)
            ->where('companies_id', $companiesId)
            ->where(fn ($q) => $q->whereNull('last_activity_at')->orWhere('last_activity_at', '<', $at))
            ->update(['last_activity_at' => $at]);
    }
}
