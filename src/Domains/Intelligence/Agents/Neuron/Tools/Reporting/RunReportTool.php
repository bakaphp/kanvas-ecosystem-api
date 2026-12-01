<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Reporting;

use Baka\Support\Str;
use Kanvas\Analytics\Reporting\DataTransferObject\AggregateRequest;
use Kanvas\Analytics\Reporting\DataTransferObject\ReportFilter;
use Kanvas\Analytics\Reporting\Services\ReportQueryService;
use Kanvas\Analytics\Reporting\Support\ReportRegistry;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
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
        . 'On a person-per-event model, set distinct_column to count people rather than '
        . 'registrations. Set group_by to get a breakdown for a chart instead of rows; it '
        . 'takes several columns and date periods ("fecha_inicio:month"). Add aggregates '
        . 'to sum, average, min or max a column (revenue, satisfaction) per group.';

    private const int DEFAULT_GROUP_LIMIT = 200;

    private const array FILE_LIST_OPERATORS = ['IN', 'NOT IN'];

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
        ?int $tenant_company_id = null
    ): array {
        if (($refusal = $this->narrowReadScope($tenant_company_id)) !== null) {
            return $refusal;
        }

        try {
            $definition = new ReportRegistry()->find($this->app, $model);
            $service = new ReportQueryService();
            [$parsed, $readFromFile] = $this->parseFilters($filters ?? []);
            $distinct = Str::trimToNull($distinct_column);
            $groupBy = Str::commaList($group_by);
            $counts = $service->count(
                $definition,
                $this->app,
                $this->auditedReadScope(),
                $parsed,
                $distinct
            );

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
                    'model' => $model,
                    'grain' => $definition->grain()->description(),
                    ...$this->fileNote($readFromFile),
                    'group_by' => array_map(ReportQueryService::groupingKey(...), $groupBy),
                    'total_rows' => $counts['rows'],
                    'total_distinct' => $counts['distinct'],
                    'truncated' => count($breakdown) >= $request->limit,
                    'breakdown' => $breakdown,
                ];
            }

            $rows = $service->search(
                $definition,
                $this->app,
                $this->auditedReadScope(),
                $parsed,
                select: Str::commaList($select) ?: null,
                limit: $limit ?? 50,
                orderBy: Str::trimToNull($order_by),
                descending: $descending ?? false,
            );

            return [
                'model' => $model,
                'grain' => $definition->grain()->description(),
                ...$this->fileNote($readFromFile),
                'total_rows' => $counts['rows'],
                'total_distinct' => $counts['distinct'],
                'returned' => count($rows),
                'truncated' => $counts['rows'] > count($rows),
                'rows' => $rows,
            ];
        } catch (Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * @param array<int, mixed> $filters
     *
     * @return array{0: list<ReportFilter>, 1: array<string, int>} the filters, and how many distinct values
     *                                                             each file-fed column was given
     */
    private function parseFilters(array $filters): array
    {
        $parsed = [];
        $readFromFile = [];

        foreach ($filters as $filter) {
            if ($filter instanceof ReportFilter) {
                $parsed[] = $filter;

                continue;
            }

            $fromFile = $this->filterFromFile((array) $filter);

            if ($fromFile !== null) {
                $readFromFile[$fromFile->column] = count($fromFile->value);
            }

            $parsed[] = $fromFile ?? ReportFilter::fromArray((array) $filter);
        }

        return [$parsed, $readFromFile];
    }

    /**
     * A filter whose list is a column of an attached file, read here so it never passes through the
     * prompt. Null when the filter names no file.
     *
     * @param array<string, mixed> $filter
     */
    private function filterFromFile(array $filter): ?ReportFilter
    {
        $fileId = (int) ($filter['file_id'] ?? 0);

        if ($fileId <= 0) {
            return null;
        }

        $operator = strtoupper(trim((string) ($filter['operator'] ?? 'IN')));

        if (! in_array($operator, self::FILE_LIST_OPERATORS, true)) {
            throw new ValidationException('file_id only works with the IN and NOT IN operators.');
        }

        $values = array_values(array_unique(array_filter(
            $this->tenantFileColumn($fileId, trim((string) ($filter['file_column'] ?? ''))),
            fn (string $value): bool => $value !== '',
        )));

        if ($values === []) {
            throw new ValidationException('That file column holds no values to filter by.');
        }

        return new ReportFilter((string) ($filter['column'] ?? ''), $operator, $values);
    }

    /**
     * The model never sees the list, so it is told how long it was: "312 of the 5,610 emails in your
     * file" is an answer, "312" alone is not.
     *
     * @param array<string, int> $readFromFile
     *
     * @return array{values_read_from_file?: array<string, int>}
     */
    private function fileNote(array $readFromFile): array
    {
        return $readFromFile === [] ? [] : ['values_read_from_file' => $readFromFile];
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
