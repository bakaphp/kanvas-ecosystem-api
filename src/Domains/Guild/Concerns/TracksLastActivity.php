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
     * Half-open: `>= from`, `< to`, either end optional. Both scopes fall back to `updated_at` for a
     * record not stamped since the column was added, so it neither drops out of a window nor sorts
     * as if it never moved.
     */
    public function scopeLastActivityWithin(Builder $query, ?CarbonInterface $from, ?CarbonInterface $to): Builder
    {
        $lastActivity = self::lastActivityExpression($query);

        return $query
            ->when($from !== null, fn (Builder $q): Builder => $q->whereRaw($lastActivity . ' >= ?', [$from]))
            ->when($to !== null, fn (Builder $q): Builder => $q->whereRaw($lastActivity . ' < ?', [$to]));
    }

    public function scopeOrderByLastActivity(Builder $query, string $direction = 'desc'): Builder
    {
        return $query->orderByRaw(self::lastActivityExpression($query) . ($direction === 'asc' ? ' asc' : ' desc'));
    }

    private static function lastActivityExpression(Builder $query): string
    {
        return sprintf(
            'COALESCE(%s, %s)',
            $query->qualifyColumn('last_activity_at'),
            $query->qualifyColumn('updated_at'),
        );
    }

    /**
     * Quietly and without timestamps: a note must not move `updated_at`, fire the model's observers
     * (cache clears, CRM pushes) or hit the saving hook, which would overwrite the note's time.
     */
    public function recordActivity(CarbonInterface $at): void
    {
        if (($this->last_activity_at ?? $this->updated_at)?->gte($at)) {
            return;
        }

        static::withoutTimestamps(fn () => $this->updateQuietly(['last_activity_at' => $at]));
    }
}
