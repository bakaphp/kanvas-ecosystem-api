<?php

declare(strict_types=1);

namespace Kanvas\Analytics\Actions;

use Baka\Contracts\AppInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Analytics\DataTransferObject\AnalyticsCount;
use Kanvas\Analytics\DataTransferObject\AnalyticsGroupBy;
use Kanvas\Analytics\DataTransferObject\AnalyticsRequest;
use Kanvas\Analytics\Support\PeriodFormatter;
use Kanvas\Analytics\Support\Sql;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\CompanyScope;

/**
 * Shared analytics aggregation action. Every analytics resolver funnels through this.
 *
 * Returns a standard shape:
 *  [
 *    'periods'     => [['period' => 'YYYY-...', 'count' => int, 'total' => float|null], ...],
 *    'total'       => int,
 *    'total_value' => float|null,            // present only when sumColumn is set
 *    '<by_*>'      => [['name' => ..., 'key' => ..., 'count' => int, 'total' => float|null], ...],
 *  ]
 *
 * Multi-tenancy scoping (apps_id + companies_id + is_deleted) is applied FIRST, before any
 * caller-supplied scope — it is architecturally impossible to bypass. See
 * docs/unified-analytics-queries-plan.md §5.3.
 */
class BuildAnalyticsAction
{
    /**
     * @param  class-string<Model>  $model  Eloquent model class to aggregate over.
     * @param  string  $createdAtColumn  Timestamp column used for bucketing (defaults to `created_at`).
     * @param  array<string, AnalyticsGroupBy>  $groupBys  Map of output field name → group-by spec.
     *                                                   Example: ['by_status' => new AnalyticsGroupBy('leads_status_id', ...)]
     * @param  string|null  $sumColumn  Column to sum for `total_value` and per-period `total`. Null = count-only.
     * @param  Closure|null  $extraScopes  Optional callable(Builder $query): Builder — applied AFTER tenant scope.
     * @param  array<string, string|AnalyticsCount>  $countColumns  Output key → a column counted where set,
     *                                               or a fuller condition; `counts` in total, per period and
     *                                               per group-by row.
     */
    public function __construct(
        protected readonly string $model,
        protected readonly AppInterface $app,
        protected readonly Companies|CompanyScope $company,
        protected readonly AnalyticsRequest $request,
        protected readonly array $groupBys = [],
        protected readonly ?string $sumColumn = null,
        protected readonly ?Closure $extraScopes = null,
        protected readonly string $createdAtColumn = 'created_at',
        protected readonly array $countColumns = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(): array
    {
        $periods = $this->periods();
        $total = $this->total();

        $result = [
            'periods' => $periods,
            'total' => $total,
        ];

        if ($this->countColumns !== []) {
            $result['counts'] = $this->totalCounts();
        }

        if ($this->sumColumn !== null) {
            $result['total_value'] = (float) array_sum(array_map(
                static fn (array $row): float => (float) ($row['total'] ?? 0.0),
                $periods,
            ));
        }

        foreach ($this->groupBys as $outputKey => $groupBy) {
            $result[$outputKey] = $this->categoryBreakdown($groupBy);
        }

        return $result;
    }

    /**
     * Build a fresh base query with tenant scope + date range + extra scopes applied.
     * ALWAYS filters apps_id, companies_id, is_deleted. Non-negotiable.
     */
    protected function baseQuery(): Builder
    {
        /** @var Model $instance */
        $instance = new $this->model();
        $query = $instance->newQuery();

        $table = $instance->getTable();

        $query->where("{$table}.apps_id", $this->app->getId());
        CompanyScope::applyToQuery($query, "{$table}.companies_id", $this->company);
        $query->where("{$table}.is_deleted", 0);

        $query->whereBetween(
            "{$table}.{$this->createdAtColumn}",
            [$this->request->from->copy()->utc(), $this->request->to->copy()->utc()],
        );

        if ($this->extraScopes !== null) {
            ($this->extraScopes)($query);
        }

        return $query;
    }

    /**
     * @return array<int, array{period: string, count: int, total: float|null}>
     */
    protected function periods(): array
    {
        $query = $this->baseQuery();
        /** @var Model $instance */
        $instance = new $this->model();
        $table = $instance->getTable();

        $formatted = PeriodFormatter::bucketExpression(
            "{$table}.{$this->createdAtColumn}",
            $this->request->bucket,
            $this->request->timezone,
        );

        $selects = [
            "{$formatted['sql']} as period",
            'COUNT(*) as aggregate_count',
        ];
        $bindings = $formatted['bindings'];

        if ($this->sumColumn !== null) {
            $selects[] = 'COALESCE(SUM(' . Sql::identifier($this->sumColumn) . '), 0) as aggregate_total';
        }

        $counts = $this->countSelects($table);
        $selects = [...$selects, ...$counts['sql']];

        $rows = $query
            ->selectRaw(implode(', ', $selects), [...$bindings, ...$counts['bindings']])
            ->groupBy('period')
            ->orderBy('period', 'asc')
            ->get();

        return $rows->map(fn ($row): array => [
            'period' => (string) $row->period,
            'count' => (int) $row->aggregate_count,
            'total' => $this->sumColumn !== null ? (float) $row->aggregate_total : null,
            ...($this->countColumns !== [] ? ['counts' => $this->countsOf($row)] : []),
        ])->all();
    }

    protected function total(): int
    {
        return (int) $this->baseQuery()->count();
    }

    /**
     * @return array<string, int>
     */
    protected function totalCounts(): array
    {
        /** @var Model $instance */
        $instance = new $this->model();
        $counts = $this->countSelects($instance->getTable());

        return $this->countsOf(
            $this->baseQuery()->selectRaw(implode(', ', $counts['sql']), $counts['bindings'])->first()
        );
    }

    /**
     * @return array{sql: list<string>, bindings: list<string>}
     */
    protected function countSelects(string $table): array
    {
        $selects = [];
        $bindings = [];

        foreach ($this->countColumns as $key => $count) {
            $condition = (is_string($count) ? new AnalyticsCount($count) : $count)->condition($table);
            $selects[] = 'COUNT(CASE WHEN ' . $condition['sql'] . ' THEN 1 END) as ' . Sql::identifier('count_' . $key);
            $bindings = [...$bindings, ...$condition['bindings']];
        }

        return ['sql' => $selects, 'bindings' => $bindings];
    }

    /**
     * @return array<string, int>
     */
    protected function countsOf(?object $row): array
    {
        $counts = [];

        foreach (array_keys($this->countColumns) as $key) {
            $counts[$key] = (int) ($row?->{'count_' . $key} ?? 0);
        }

        return $counts;
    }

    /**
     * @return array<int, array{name: string, key: string|null, count: int, total: float|null}>
     */
    protected function categoryBreakdown(AnalyticsGroupBy $groupBy): array
    {
        $query = $this->baseQuery();
        /** @var Model $instance */
        $instance = new $this->model();
        $table = $instance->getTable();
        $quotedColumn = Sql::identifier($table . '.' . $groupBy->column);

        $sumColumn = $groupBy->sumColumn ?? $this->sumColumn;

        $selects = [
            "{$quotedColumn} as category_key",
            'COUNT(*) as aggregate_count',
        ];

        if ($sumColumn !== null) {
            $selects[] = 'COALESCE(SUM(' . Sql::identifier($sumColumn) . '), 0) as aggregate_total';
        }

        $counts = $this->countSelects($table);

        $rows = $query
            ->selectRaw(implode(', ', [...$selects, ...$counts['sql']]), $counts['bindings'])
            ->groupBy("{$table}.{$groupBy->column}")
            ->orderByDesc('aggregate_count')
            ->get();

        $labelMap = $this->resolveLabels($groupBy, $rows->pluck('category_key')->all());

        return $rows->map(function ($row) use ($groupBy, $sumColumn, $labelMap): array {
            $key = $row->category_key;
            $keyString = $key === null ? null : (string) $key;

            return [
                'name' => $this->labelFor($groupBy, $key, $labelMap),
                'key' => $keyString,
                'count' => (int) $row->aggregate_count,
                'total' => $sumColumn !== null ? (float) $row->aggregate_total : null,
                ...($this->countColumns !== [] ? ['counts' => $this->countsOf($row)] : []),
            ];
        })->all();
    }

    /**
     * @param  array<int, mixed>  $keys
     * @return array<string, string>
     */
    protected function resolveLabels(AnalyticsGroupBy $groupBy, array $keys): array
    {
        if ($groupBy->relation === null || $groupBy->labelColumn === null) {
            return [];
        }

        $nonNullKeys = array_values(array_filter($keys, static fn ($k) => $k !== null));
        if ($nonNullKeys === []) {
            return [];
        }

        /** @var Model $instance */
        $instance = new $this->model();
        $relation = $instance->{$groupBy->relation}();
        $related = $relation->getRelated();
        $ownerKey = $relation->getOwnerKeyName();

        $relatedRows = $related->newQuery()
            ->whereIn($ownerKey, $nonNullKeys)
            ->get([$ownerKey, $groupBy->labelColumn]);

        $map = [];
        foreach ($relatedRows as $relatedRow) {
            $map[(string) $relatedRow->{$ownerKey}] = (string) ($relatedRow->{$groupBy->labelColumn} ?? '');
        }

        return $map;
    }

    /**
     * @param  array<string, string>  $labelMap
     */
    protected function labelFor(AnalyticsGroupBy $groupBy, mixed $key, array $labelMap): string
    {
        if ($groupBy->labelResolver !== null) {
            return (string) ($groupBy->labelResolver)($key);
        }

        if ($key === null) {
            return '—';
        }

        $keyString = (string) $key;

        return $labelMap[$keyString] ?? $keyString;
    }
}
