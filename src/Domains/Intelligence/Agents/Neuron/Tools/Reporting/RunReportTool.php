<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Reporting;

use Baka\Support\Str;
use Kanvas\Analytics\Reporting\Contracts\ReportDefinitionInterface;
use Kanvas\Analytics\Reporting\DataTransferObject\AggregateRequest;
use Kanvas\Analytics\Reporting\DataTransferObject\ReportColumn;
use Kanvas\Analytics\Reporting\DataTransferObject\ReportFilter;
use Kanvas\Analytics\Reporting\Services\ReportQueryService;
use Kanvas\Analytics\Reporting\Support\ReportRegistry;
use Kanvas\Connectors\Apollo\Services\CsvExportService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Exporters\RecordExporterRegistry;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesFilesystemForTool;
use NeuronAI\Tools\ArrayProperty;
use NeuronAI\Tools\ObjectProperty;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

/**
 * Query a flat reporting table.
 *
 * The agent supplies filters, never SQL. Column names are validated against the definition and
 * the company predicate is injected by the query service, so neither tenant scope nor the schema
 * is reachable from tool input.
 *
 * Rows and distinct counts are both returned because at a person × event grain they answer
 * different questions — counting rows counts registrations, not people.
 *
 * The breakdown runs on the same `aggregate()` the `reportAggregate` GraphQL query uses, so the
 * agent and the reports screen can answer exactly the same questions. With no `aggregates` each
 * group carries `total` (and `distinct_total` with `distinct_column`), the shape existing prompts
 * read.
 */
#[AgentTool(name: 'Run Report', category: 'reporting')]
class RunReportTool extends Tool
{
    use TrackByInputs;
    use HasKanvasContext;
    use ResolvesFilesystemForTool;

    protected string $name = 'run_report';

    protected ?string $description = 'Query a reporting model with filters and get back rows plus counts. '
        . 'Call describe_report_model first to get the column names. Filters are ANDed. '
        . 'To check a list from an ATTACHED FILE (e.g. "which of the emails in this sheet are inactive"), give an '
        . 'IN filter file_id + file_column instead of value: the whole column is read on the server, however '
        . 'long, so never retype rows from a file. '
        . 'When the user wants the LIST and it is longer than fits in a reply, set as_file=true: the same query '
        . 'comes back as a CSV link holding every row. Hand over the link; never page a long list into chat. '
        . 'On a person-per-event model, set distinct_column to count people rather than '
        . 'registrations. Set group_by to get a breakdown for a chart instead of rows; it '
        . 'takes several columns and date periods ("fecha_inicio:month"). Add aggregates '
        . 'to sum, average, min or max a column (revenue, satisfaction) per group.';

    private const int DEFAULT_GROUP_LIMIT = 200;

    /** Rows times columns: what bounds the memory a file costs, so a wide model is asked for fewer columns. */
    protected const int MAX_FILE_CELLS = 500_000;

    protected const int MAX_FILE_ROWS = RecordExporterRegistry::MAX_ROWS;

    protected const int FILE_PAGE_ROWS = ReportQueryService::MAX_LIMIT;

    private const int SUGGESTED_VALUES = 30;

    private const array FILE_LIST_OPERATORS = ['IN', 'NOT IN'];

    private const array TYPED_VALUE_OPERATORS = ['=', 'IN'];

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'model',
                type: PropertyType::STRING,
                description: 'Model name from describe_report_model, e.g. "ejecutivo".',
                required: true,
            ),
            // ArrayProperty, not a bare PropertyType::ARRAY: Gemini requires `items` on every
            // array and rejects the whole tool list without it — one malformed declaration takes
            // down every other tool in the turn, not just this one.
            new ArrayProperty(
                name: 'filters',
                description: 'Conditions, ANDed.',
                required: false,
                items: new ObjectProperty(
                    name: 'filter',
                    description: 'One condition, e.g. {"column":"nivel","operator":"=","value":"Gerencial"}.',
                    properties: [
                        new ToolProperty(
                            name: 'column',
                            type: PropertyType::STRING,
                            description: 'Column name exactly as describe_report_model lists it.',
                            required: true,
                        ),
                        new ToolProperty(
                            name: 'operator',
                            type: PropertyType::STRING,
                            description: 'MEMBER OF works on multi-valued columns only — check '
                                . 'multi_valued in describe_report_model.',
                            required: true,
                            enum: ReportFilter::OPERATORS,
                        ),
                        new ToolProperty(
                            name: 'value',
                            type: PropertyType::STRING,
                            description: 'What to compare against. Omit for IS NULL / IS NOT NULL. For '
                                . 'IN, NOT IN and BETWEEN pass a comma-separated list, e.g. '
                                . '"CONFIRMADO, PROGRAMA" or "2025-01-01, 2025-12-31".',
                            required: false,
                        ),
                        // Two flat scalars, not an object or a union on `value`: Gemini rejects both
                        // and a rejected declaration takes the whole tool list down with it.
                        new ToolProperty(
                            name: 'file_id',
                            type: PropertyType::INTEGER,
                            description: 'IN / NOT IN only: take the list from this attached file (its '
                                . 'filesystem_id) instead of value. Requires file_column.',
                            required: false,
                        ),
                        new ToolProperty(
                            name: 'file_column',
                            type: PropertyType::STRING,
                            description: 'With file_id: the header of the column to read, e.g. "Email".',
                            required: false,
                        ),
                    ],
                ),
            ),
            new ToolProperty(
                name: 'distinct_column',
                type: PropertyType::STRING,
                description: 'Count unique values of this column as well as rows. On "inscripcion" use '
                    . '"peoples_id" to count people instead of registrations.',
                required: false,
            ),
            new ToolProperty(
                name: 'group_by',
                type: PropertyType::STRING,
                description: 'Return one row per group instead of raw rows — use for charts. Comma-'
                    . 'separated for several columns ("empresa_id, empresa"). A date column takes a '
                    . 'period suffix: "fecha_inicio:month" (also :day, :quarter, :year); it comes back '
                    . 'as "fecha_inicio_month" and is sorted oldest first.',
                required: false,
            ),
            new ArrayProperty(
                name: 'aggregates',
                description: 'Values per group. Omit to get "total" (row count) and, with '
                    . 'distinct_column, "distinct_total".',
                required: false,
                items: new ObjectProperty(
                    name: 'aggregate',
                    description: 'e.g. {"function":"SUM","column":"precio","alias":"ingreso"}.',
                    properties: [
                        new ToolProperty(
                            name: 'function',
                            type: PropertyType::STRING,
                            description: 'COUNT needs no column; the rest do.',
                            required: true,
                            enum: AggregateRequest::FUNCTIONS,
                        ),
                        new ToolProperty(
                            name: 'column',
                            type: PropertyType::STRING,
                            description: 'Column to aggregate.',
                            required: false,
                        ),
                        new ToolProperty(
                            name: 'alias',
                            type: PropertyType::STRING,
                            description: 'Key for this value in each row: lowercase letters, digits, underscores.',
                            required: false,
                        ),
                    ],
                ),
            ),
            new ToolProperty(
                name: 'order_by',
                type: PropertyType::STRING,
                description: 'Sort by an aggregate alias, a group_by entry, or a column. Groups default to '
                    . 'the largest "total" first; rows to their id.',
                required: false,
            ),
            new ToolProperty(
                name: 'descending',
                type: PropertyType::BOOLEAN,
                description: 'Sort direction for order_by. Defaults to true for groups, false for rows.',
                required: false,
            ),
            new ToolProperty(
                name: 'select',
                type: PropertyType::STRING,
                description: 'Rows only: comma-separated columns to return. Omit for every column.',
                required: false,
            ),
            new ToolProperty(
                name: 'limit',
                type: PropertyType::INTEGER,
                description: 'Max rows or groups to return. Defaults to 50 rows / 200 groups, hard cap 1000.',
                required: false,
            ),
            new ToolProperty(
                name: 'as_file',
                type: PropertyType::BOOLEAN,
                description: 'Rows only: return every matching row as a downloadable CSV link instead of listing '
                    . 'them. Use it whenever the user wants the list and total_rows is more than a reply should '
                    . 'carry. Pass select with the columns they need.',
                required: false,
            ),
            ...$this->tenantCompanyProperty(),
        ];
    }

    /**
     * @param array<int, mixed>|null $filters
     * @param array<int, mixed>|null $aggregates
     *
     * @return array<string, mixed>
     */
    public function __invoke(
        string $model,
        ?array $filters = null,
        ?string $distinct_column = null,
        ?string $group_by = null,
        ?array $aggregates = null,
        ?string $order_by = null,
        ?bool $descending = null,
        ?string $select = null,
        ?int $limit = null,
        ?bool $as_file = null,
        ?int $tenant_company_id = null
    ): array {
        if (($refusal = $this->narrowReadScope($tenant_company_id)) !== null) {
            return $refusal;
        }

        try {
            $definition = new ReportRegistry()->find($this->app, $model);
            $service = new ReportQueryService();
            [$parsed, $readFromFile, $typed] = $this->parseFilters($filters ?? []);
            $distinct = Str::trimToNull($distinct_column);
            $groupBy = Str::commaList($group_by);
            $counts = $service->count(
                $definition,
                $this->app,
                $this->auditedReadScope(),
                $parsed,
                $distinct
            );
            $head = [
                'model' => $model,
                'grain' => $definition->grain()->description(),
                ...($readFromFile === [] ? [] : ['values_read_from_file' => $readFromFile]),
                ...$this->valuesNotFound($definition, $typed, $counts['rows']),
            ];

            if ($groupBy !== [] || ($aggregates ?? []) !== []) {
                $request = $this->aggregateRequest(
                    $groupBy,
                    $aggregates ?? [],
                    $distinct,
                    Str::trimToNull($order_by),
                    $descending ?? true,
                    $limit ?? self::DEFAULT_GROUP_LIMIT
                );
                $breakdown = $service->aggregate(
                    $definition,
                    $this->app,
                    $this->auditedReadScope(),
                    $request,
                    $parsed
                );

                return [
                    ...$head,
                    'group_by' => array_map(ReportQueryService::groupingKey(...), $groupBy),
                    'total_rows' => $counts['rows'],
                    'total_distinct' => $counts['distinct'],
                    'truncated' => count($breakdown) >= $request->limit,
                    'breakdown' => $breakdown,
                    ...($as_file === true ? ['note' => 'No file was made: as_file returns rows, not a '
                        . 'breakdown. Call again without group_by and aggregates to get the list as a file.'] : []),
                ];
            }

            $columns = Str::commaList($select);
            $search = fn (int $limit, int $offset): array => $service->search(
                $definition,
                $this->app,
                $this->auditedReadScope(),
                $parsed,
                select: $columns ?: null,
                limit: $limit,
                offset: $offset,
                orderBy: Str::trimToNull($order_by),
                descending: $descending ?? false,
            );
            $totals = [
                'total_rows' => $counts['rows'],
                'total_distinct' => $counts['distinct'],
            ];

            if ($as_file === true) {
                return [
                    ...$head,
                    ...$totals,
                    ...$this->rowsAsFile(
                        $definition,
                        $counts['rows'],
                        $columns,
                        $search,
                    ),
                ];
            }

            $rows = $search($limit ?? 50, 0);
            $truncated = $counts['rows'] > count($rows);

            return [
                ...$head,
                ...$totals,
                'returned' => count($rows),
                'truncated' => $truncated,
                'rows' => $rows,
                ...($truncated ? ['note' => sprintf(
                    'Listing %d of %d rows. If the user wants all of them, call again with the same arguments and '
                    . 'as_file=true and give them the link; do not page the rest into chat.',
                    count($rows),
                    $counts['rows'],
                )] : []),
            ];
        } catch (Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * @param array<int, mixed> $filters
     *
     * @return array{0: list<ReportFilter>, 1: array<string, array<string, int>>, 2: list<ReportFilter>} every
     *         filter, what each file-fed column was given, and the list filters whose values the model typed
     */
    private function parseFilters(array $filters): array
    {
        $parsed = [];
        $readFromFile = [];
        $typed = [];

        foreach ($filters as $filter) {
            if ($filter instanceof ReportFilter) {
                $parsed[] = $filter;

                continue;
            }

            $fromFile = $this->filterFromFile((array) $filter);

            if ($fromFile !== null) {
                [$fileFilter, $fileCounts] = $fromFile;
                $parsed[] = $fileFilter;
                $readFromFile[$fileFilter->column] = $fileCounts;

                continue;
            }

            $typedFilter = ReportFilter::fromArray((array) $filter);
            $parsed[] = $typedFilter;

            if (in_array($typedFilter->operator, self::TYPED_VALUE_OPERATORS, true)) {
                $typed[] = $typedFilter;
            }
        }

        return [$parsed, $readFromFile, $typed];
    }

    /**
     * A filter whose list is a column of an attached file, read here so it never passes through the
     * prompt, with what the column held. Null when the filter names no file.
     *
     * The counts are separate because the model never sees the list and otherwise explains the gap
     * itself: given only "5,610 values" for a 5,800-row file, it says some rows had no usable email
     * when the 190 are repeats.
     *
     * @param array<string, mixed> $filter
     *
     * @return array{0: ReportFilter, 1: array{rows: int, blank: int, repeated: int, distinct: int}}|null
     */
    private function filterFromFile(array $filter): ?array
    {
        $fileId = (int) ($filter['file_id'] ?? 0);

        if ($fileId <= 0) {
            return null;
        }

        $operator = strtoupper(trim((string) ($filter['operator'] ?? 'IN')));

        if (! in_array($operator, self::FILE_LIST_OPERATORS, true)) {
            throw new ValidationException('file_id only works with the IN and NOT IN operators.');
        }

        $cells = $this->tenantFileColumn($fileId, trim((string) ($filter['file_column'] ?? '')));
        $filled = array_filter($cells, fn (string $value): bool => $value !== '');
        $distinct = [];

        // Folded as the report tables compare, so "A@x.com" and "a@x.com" are one value and one repeat.
        foreach ($filled as $value) {
            $distinct[Str::lowerTrim($value)] ??= $value;
        }

        if ($distinct === []) {
            throw new ValidationException('That file column holds no values to filter by.');
        }

        return [
            new ReportFilter((string) ($filter['column'] ?? ''), $operator, array_values($distinct)),
            [
                'rows' => count($cells),
                'blank' => count($cells) - count($filled),
                'repeated' => count($filled) - count($distinct),
                'distinct' => count($distinct),
            ],
        ];
    }

    /**
     * A typed value no row holds, with the values the column does hold. A status spelled "F. EXTERNA"
     * against a stored "F. EXTERNO" is an empty result like any other, so the model says "none" for it
     * beside a real count for the value it got right. Only text columns, and a single value only when
     * nothing matched at all: one that matched rows plainly exists.
     *
     * @param list<ReportFilter> $typed
     *
     * @return array{values_not_found?: array<string, array<string, list<string>>>, warning?: string}
     */
    private function valuesNotFound(ReportDefinitionInterface $definition, array $typed, int $totalRows): array
    {
        $textColumns = array_filter(
            $definition->columns(),
            fn (ReportColumn $column): bool => ! $column->multiValued && str_contains($column->type, 'char'),
        );
        $textColumns = array_map(fn (ReportColumn $column): string => $column->name, $textColumns);
        $service = new ReportQueryService();
        $notFound = [];

        foreach ($typed as $filter) {
            $asked = array_values(array_filter(
                array_map(strval(...), (array) $filter->value),
                fn (string $value): bool => $value !== '',
            ));
            $plainlyExists = count($asked) === 1 && $totalRows > 0;

            if (! in_array($filter->column, $textColumns, true) || $asked === [] || $plainlyExists) {
                continue;
            }

            $matched = $service->breakdown(
                $definition,
                $this->app,
                $this->auditedReadScope(),
                $filter->column,
                [new ReportFilter($filter->column, 'IN', $asked)],
            );
            $held = array_map(fn (array $row): string => Str::lowerTrim((string) $row[$filter->column]), $matched);
            $missing = array_values(array_filter(
                $asked,
                fn (string $value): bool => ! in_array(Str::lowerTrim($value), $held, true),
            ));

            if ($missing === []) {
                continue;
            }

            $notFound[$filter->column] = [
                'asked' => $missing,
                'existing_values' => $this->mostCommonValues($definition, $filter->column),
            ];
        }

        if ($notFound === []) {
            return [];
        }

        return [
            'values_not_found' => $notFound,
            'warning' => 'Some values you filtered by do not exist in that column, so they matched nothing. Pick '
                . 'the value you meant from existing_values and run again. Do NOT tell the user there are none.',
        ];
    }

    /**
     * @return list<string>
     */
    private function mostCommonValues(ReportDefinitionInterface $definition, string $column): array
    {
        $groups = new ReportQueryService()->aggregate(
            $definition,
            $this->app,
            $this->auditedReadScope(),
            new AggregateRequest(
                groupBy: [$column],
                aggregates: ['total' => ['COUNT', null]],
                orderBy: 'total',
                limit: self::SUGGESTED_VALUES,
            ),
        );

        return array_values(array_filter(array_map(fn (array $group): string => (string) $group[$column], $groups)));
    }

    /**
     * Every matching row as a CSV, for a list too long to say. Read a page at a time because one
     * query is capped, and refused past the export ceiling or MAX_FILE_CELLS rather than cut short: a
     * file missing its tail reads as the whole list.
     *
     * @param list<string> $select
     * @param callable(int, int): array<int, array<string, mixed>> $search limit, offset
     *
     * @return array<string, mixed>
     */
    private function rowsAsFile(
        ReportDefinitionInterface $definition,
        int $totalRows,
        array $select,
        callable $search,
    ): array {
        if ($totalRows === 0) {
            return ['note' => 'Nothing matched, so no file was made.'];
        }

        if ($totalRows > static::MAX_FILE_ROWS) {
            throw new ValidationException(sprintf(
                'That is %d rows; one file takes up to %d. Narrow the filters and export each part.',
                $totalRows,
                static::MAX_FILE_ROWS,
            ));
        }

        $width = $select === [] ? count($definition->columns()) : count($select);

        if ($totalRows * $width > static::MAX_FILE_CELLS) {
            throw new ValidationException(sprintf(
                'That is %d rows of %d columns, more than one file takes. Pass select with only the columns the '
                . 'user needs, or narrow the filters.',
                $totalRows,
                $width,
            ));
        }

        $rows = [];

        for ($offset = 0; $offset < $totalRows; $offset += static::FILE_PAGE_ROWS) {
            $page = $search(static::FILE_PAGE_ROWS, $offset);

            if ($page === []) {
                break;
            }

            array_push($rows, ...$page);
        }

        $labels = [];

        foreach ($definition->columns() as $column) {
            $labels[$column->name] = $column->label ?? $column->name;
        }

        $columns = array_keys($rows[0] ?? []);
        $file = app(CsvExportService::class)->export(
            $this->app,
            $this->company,
            $this->user,
            'report-' . $definition->model(),
            array_map(fn (string $column): string => $labels[$column] ?? $column, $columns),
            array_map(array_values(...), $rows),
        );

        return [
            'file_url' => $file['file_url'],
            'row_count' => $file['row_count'],
            'columns' => $columns,
            'note' => 'Every matching row is in the file. Give the user the link; do not list the rows.',
        ];
    }

    /**
     * @param list<string> $groupBy
     * @param array<int, mixed> $aggregates
     */
    private function aggregateRequest(
        array $groupBy,
        array $aggregates,
        ?string $distinctColumn,
        ?string $orderBy,
        bool $descending,
        int $limit
    ): AggregateRequest {
        $aggregates = array_map(fn ($aggregate) => (array) $aggregate, $aggregates);
        $defaulted = $aggregates === [];

        if ($defaulted) {
            $aggregates[] = ['function' => 'COUNT', 'alias' => 'total'];

            if ($distinctColumn !== null) {
                $aggregates[] = ['function' => 'COUNT_DISTINCT', 'column' => $distinctColumn, 'alias' => 'distinct_total'];
            }
        }

        // A date period reads left to right in time, which the service does when nothing else is
        // asked for. Anything else sorts the biggest group first.
        $hasPeriod = array_filter($groupBy, fn (string $column) => str_contains($column, ':')) !== [];

        return AggregateRequest::fromInput(
            aggregates: $aggregates,
            groupBy: $groupBy,
            orderBy: $orderBy ?? ($defaulted && ! $hasPeriod ? 'total' : null),
            descending: $descending,
            limit: $limit,
        );
    }
}
