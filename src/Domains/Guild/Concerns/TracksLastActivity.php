<?php

declare(strict_types=1);

namespace Kanvas\Guild\Concerns;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Kanvas\SystemModules\Models\SystemModules;

/**
 * `last_activity_at` is when a note or message was last attached to the record; `updated_at` stays
 * the moment the row itself changed. A record has "moved" when either one did, which is what an agent
 * asked "what moved today" has to answer: a rep who only leaves a note never touches the row.
 *
 * @property Carbon|null $last_activity_at
 */
trait TracksLastActivity
{
    public function initializeTracksLastActivity(): void
    {
        $this->mergeCasts(['last_activity_at' => 'datetime']);
    }

    /**
     * The `system_modules` values a message attached to this model can carry. Older clients (Sales
     * Assist) still attach under the legacy namespace, which `AppModuleMessage::entityClass()` does not
     * map back for every model.
     *
     * @return list<string>
     */
    public static function activityModuleNames(): array
    {
        return array_values(array_unique([static::class, SystemModules::getLegacyNamespace(static::class)]));
    }

    /**
     * Through the base query builder, so a note neither moves `updated_at` nor fires the model's
     * observers (cache clears, CRM pushes). Only ever moves forward, so a late queued listener can't
     * pull a newer value back. The company must match: a message can be associated with any record id
     * of the app, and one sent from another company must not move this company's record.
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

    /**
     * Half-open: `>= from` and `< to`, either end optional.
     */
    public function scopeMovedWithin(Builder $query, ?CarbonInterface $from, ?CarbonInterface $to): Builder
    {
        if ($from === null && $to === null) {
            return $query;
        }

        $updatedAt = $query->qualifyColumn('updated_at');
        $activityAt = $query->qualifyColumn('last_activity_at');

        return $query->where(
            fn (Builder $q): Builder => $q
                ->where(fn (Builder $w): Builder => self::whereInWindow($w, $updatedAt, $from, $to))
                ->orWhere(fn (Builder $w): Builder => self::whereInWindow($w, $activityAt, $from, $to))
        );
    }

    /**
     * The record's latest movement, edit or note, falls inside [from, to]: nothing moved after `to`,
     * something did at or after `from`.
     */
    public function scopeLastMovedBetween(Builder $query, CarbonInterface $from, CarbonInterface $to): Builder
    {
        $updatedAt = $query->qualifyColumn('updated_at');
        $activityAt = $query->qualifyColumn('last_activity_at');

        return $query
            ->where(fn (Builder $q): Builder => $q->whereNull($updatedAt)->orWhere($updatedAt, '<=', $to))
            ->where(fn (Builder $q): Builder => $q->whereNull($activityAt)->orWhere($activityAt, '<=', $to))
            ->where(fn (Builder $q): Builder => $q->where($updatedAt, '>=', $from)->orWhere($activityAt, '>=', $from));
    }

    public function scopeOrderByLastMoved(Builder $query, string $direction = 'desc'): Builder
    {
        $updatedAt = $query->qualifyColumn('updated_at');
        $activityAt = $query->qualifyColumn('last_activity_at');

        return $query->orderByRaw(sprintf(
            'GREATEST(COALESCE(%1$s, %2$s), COALESCE(%2$s, %1$s)) %3$s',
            $updatedAt,
            $activityAt,
            $direction === 'asc' ? 'asc' : 'desc',
        ));
    }

    public function lastMovedAt(): ?Carbon
    {
        $updatedAt = $this->updated_at !== null ? Carbon::parse($this->updated_at) : null;

        if ($this->last_activity_at === null || ($updatedAt !== null && $updatedAt->gt($this->last_activity_at))) {
            return $updatedAt;
        }

        return $this->last_activity_at;
    }

    private static function whereInWindow(
        Builder $query,
        string $column,
        ?CarbonInterface $from,
        ?CarbonInterface $to
    ): Builder {
        return $query
            ->when($from !== null, fn (Builder $q): Builder => $q->where($column, '>=', $from))
            ->when($to !== null, fn (Builder $q): Builder => $q->where($column, '<', $to));
    }
}
