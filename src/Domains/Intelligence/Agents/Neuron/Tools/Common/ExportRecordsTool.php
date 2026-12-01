<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Common;

use Kanvas\Connectors\Apollo\Services\CsvExportService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Exporters\RecordExporterInterface;
use Kanvas\Intelligence\Agents\Neuron\Exporters\RecordExporterRegistry;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\DecodesJsonObjectParam;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesFilesystemForTool;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;
use Throwable;

/**
 * General-purpose CSV exporter: turns a filtered list of records into a downloadable file and returns
 * a file reference (never inline rows). One cross-domain agent tool — the record types (people,
 * organizations, event participants, products, employees, orders, …) come from RecordExporterRegistry,
 * so a new domain is a new exporter class, not a new tool. Company-scoped. For the specialized
 * data-quality exports use export_changes / export_bounces.
 */
#[AgentTool(
    name: 'Export Records',
    description: 'Generate a downloadable CSV of a list of Kanvas records (leads, people, orders, ...) with fixed columns per record type, and return its file URL and row count.',
    category: 'common',
)]
class ExportRecordsTool extends Tool
{
    use DecodesJsonObjectParam;
    use HasKanvasContext;
    use ResolvesFilesystemForTool;

    protected string $name = 'export_records';

    public function __construct()
    {
        $this->description = 'Generate a downloadable CSV of a list of records and return its file URL + row count. '
            . 'Use when the user asks to "download", "export", "give me a CSV/file/list" of any of these. '
            . 'The columns are fixed per record_type; when the user wants their OWN columns, or the rows '
            . 'come from them rather than from Kanvas, use export_table instead. '
            . 'record_type and its filters (pass filters as an object): '
            . new RecordExporterRegistry()->describe() . '.';
    }

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'record_type',
                type: PropertyType::STRING,
                description: 'What to export.',
                required: true,
                enum: new RecordExporterRegistry()->types(),
            ),
            new ToolProperty(
                name: 'filters',
                type: PropertyType::STRING,
                description: 'A JSON object of filters for the chosen record_type, passed as a string (the '
                    . 'record_type list in this tool\'s description names the accepted keys per type). '
                    . 'Omit it, or pass "{}", for no filters.',
                required: false,
            ),
            ...$this->tenantCompanyProperty(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(string $record_type, array|string|null $filters = null, ?int $tenant_company_id = null): array
    {
        if (($refusal = $this->narrowReadScope($tenant_company_id)) !== null) {
            return $refusal;
        }

        $filters = $this->decodeJsonObjectParam($filters);
        $registry = new RecordExporterRegistry();
        $exporter = $registry->for($record_type);

        if ($exporter === null) {
            return ['error' => 'Unknown record_type "' . $record_type . '". Valid types: '
                . implode(', ', $registry->types()) . '.'];
        }

        try {
            unset($filters[RecordExporterInterface::FILE_VALUES_FILTER]);

            if (isset($filters['filesystem_id'])) {
                $filters[RecordExporterInterface::FILE_VALUES_FILTER] = $this->tenantFileColumn(
                    (int) $filters['filesystem_id'],
                    trim((string) ($filters['column'] ?? '')),
                );
            }

            $rows = $exporter->rows($this->app, $this->auditedReadScope(), $filters);
        } catch (ValidationException $e) {
            return ['error' => $e->getMessage()];
        } catch (Throwable $e) {
            report($e);

            return ['error' => 'The export failed unexpectedly. Do not retry; tell the user the export is unavailable right now.'];
        }

        return app(CsvExportService::class)->export(
            $this->app,
            $this->company,
            $this->user,
            $record_type,
            $exporter->headers(),
            $rows,
        );
    }
}
