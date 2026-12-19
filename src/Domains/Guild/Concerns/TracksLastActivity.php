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
     * Quietly and without timestamps: a note must not move `updated_at`, fire the model's observers
     * (cache clears, CRM pushes) or hit the saving hook, which would overwrite the note's time.
     */
    public function recordActivity(CarbonInterface $at): void
    {
        if ($this->last_activity_at?->gte($at)) {
            return;
        }

        $this->timestamps = false;
        $this->updateQuietly(['last_activity_at' => $at]);
        $this->timestamps = true;
    }
}
