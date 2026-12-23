<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Services;

use Baka\Support\Str;
use Baka\Users\Contracts\UserInterface;
use Closure;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Filesystem\Actions\CreateFilesystemMapperAction;
use Kanvas\Filesystem\Actions\UpdateFilesystemMapperAction;
use Kanvas\Filesystem\DataTransferObject\FilesystemMapper as FilesystemMapperData;
use Kanvas\Filesystem\DataTransferObject\FilesystemMapperUpdate;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Filesystem\Models\FilesystemMapper;
use Kanvas\Filesystem\Services\FilesystemRowMapper;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Filesystem\Services\FileTextExtractor;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Imports\Services\MappedCsvService;
use Kanvas\Scribe\PdfIngest\Contracts\PdfClassifierServiceInterface;
use Kanvas\Scribe\PdfIngest\Traits\ResolvesPdfClassifierTrait;
use Kanvas\Scribe\SalesOrders\Intake\Agents\CustomerPoColumnMapAgent;
use Kanvas\Scribe\SalesOrders\Intake\Agents\CustomerPoDocumentAgent;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\ParsedCustomerPo;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\ParsedCustomerPoLine;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoParseStatusEnum;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use Laravel\Ai\Responses\StructuredAgentResponse;

/**
 * Turns a customer's PO into header + lines, whatever its layout. A table (CSV, XLS, XLSX) is read by code
 * through a column map: the model proposes the map once per layout from a sample, the map is checked against
 * the data, and a map that passes is saved as a `FilesystemMapper` so the next PO in that layout needs no
 * model call for its lines. A PDF or a picture is read by the accounting inbox's classifier, the same call
 * that classifies it, never by a second extractor. Only a PO typed as text goes to the document agent.
 */
class CustomerPoParser
{
    use ResolvesPdfClassifierTrait;

    /**
     * The fields a column map may name, in `FilesystemMapper` form: field → column header.
     */
    public const array FIELDS = [
        'upc',
        'sku',
        'customer_code',
        'description',
        'quantity',
        'quantity_unit',
        'unit_price',
        'line_total',
    ];

    private const array IDENTIFIER_FIELDS = ['upc', 'sku', 'customer_code', 'description'];

    private const array ITEM_CODE_FIELDS = ['upc', 'sku', 'customer_code'];
    private const array SPREADSHEET_FORMATS = ['xlsx', 'xls', 'ods'];
    private const array DELIMITED_FORMATS = ['csv', 'tsv', 'txt'];

    /**
     * What may reach the document agent as text. Intake's own list, not whatever FileTextExtractor reads: a
     * format added there for reading or indexing (a slide deck) must not become a way to register an order.
     */
    private const array TEXT_DOCUMENT_FORMATS = ['txt', 'csv', 'tsv', 'docx', 'json', 'ndjson', 'xml'];
    private const int SAMPLE_ROWS = 20;
    private const int DOCUMENT_CHUNK_CHARS = 12000;
    private const float CHECK_PASS_RATE = 0.8;
    private const float MAX_UNREADABLE_RATE = 0.5;
    /** Each sheet with an unknown layout costs a model call, so only so many are tried. */
    private const int MAX_SHEETS_TRIED = 5;
    private const string LAYOUT_NAME_PREFIX = 'customer-po';

    public function __construct(
        private readonly Apps $app,
        private readonly Companies $seller,
        private readonly UserInterface $user,
        private readonly MappedCsvService $csv = new MappedCsvService(),
        private readonly FileTextExtractor $extractor = new FileTextExtractor(),
        private readonly ?PdfClassifierServiceInterface $classifier = null,
    ) {
    }

    /**
     * @param array<string, string>|null $columnMap a person's correction (field → column header)
     */
    public function parseFile(
        Filesystem $file,
        ?Organization $buyer = null,
        ?string $notes = null,
        ?array $columnMap = null
    ): ParsedCustomerPo {
        $bytes = FilesystemServices::readBytes($file);

        if ($this->isDocument($bytes)) {
            $classified = ($this->classifier ?? $this->defaultPdfClassifier())->classify(
                $file,
                ['company_name' => $this->seller->name]
            );

            return $this->parseExtraction((array) $classified->extracted);
        }

        return $this->parseBytes(
            $bytes,
            $buyer,
            $notes,
            $columnMap
        );
    }

    /**
     * The classifier's extraction of a PDF or a picture (`extracted_payload` of the ingest log).
     *
     * @param array<string, mixed> $extracted
     */
    public function parseExtraction(array $extracted, string $format = 'pdf'): ParsedCustomerPo
    {
        $lines = [];

        foreach ((array) ($extracted['line_items'] ?? []) as $line) {
            if (is_array($line)) {
                $lines[] = $this->documentLine($line + ['quantity' => $line['qty'] ?? null], count($lines) + 1);
            }
        }

        $header = [
            'po_number' => $extracted['po_number'] ?? null,
            'po_date' => $extracted['issue_date'] ?? null,
            'buyer_name' => $extracted['customer_name'] ?? null,
            'buyer_email' => $extracted['customer_email'] ?? null,
            'ship_to' => $extracted['ship_to'] ?? [],
            'notes' => $extracted['notes'] ?? null,
        ];

        return $this->documentPo($format, $header, $lines);
    }

    /**
     * @param array<string, string>|null $columnMap a person's correction (field → column header)
     */
    public function parseBytes(
        string $bytes,
        ?Organization $buyer = null,
        ?string $notes = null,
        ?array $columnMap = null
    ): ParsedCustomerPo {
        $format = $this->extractor->formatOf($bytes);

        if (in_array($format, self::SPREADSHEET_FORMATS, true)) {
            return $this->parseWorkbook(
                $format,
                $this->extractor->sheetRows($bytes, $format),
                $buyer,
                $notes,
                $columnMap
            );
        }

        if (in_array($format, self::DELIMITED_FORMATS, true)) {
            $peek = $this->csv->peek($bytes, self::SAMPLE_ROWS);

            if ($this->looksTabular($peek)) {
                return $this->parseTable(
                    'csv',
                    $peek,
                    fn (array $mapping): ?array => $this->csv->rowsUnderHeader($bytes, $mapping),
                    $buyer,
                    $notes,
                    $columnMap,
                );
            }
        }

        if ($format === null) {
            return ParsedCustomerPo::unreadable('unknown', 'The file is not a type a PO can be read from.');
        }

        if ($this->isDocument($bytes)) {
            return ParsedCustomerPo::unreadable(
                $format,
                'A PDF or a picture is read from its stored file: store it first.'
            );
        }

        if (! in_array($format, self::TEXT_DOCUMENT_FORMATS, true)) {
            return ParsedCustomerPo::unreadable($format, 'The file is not a type a PO can be read from.');
        }

        $text = $this->extractor->extractFrom($bytes, $format);

        return trim($text) === ''
            ? ParsedCustomerPo::unreadable($format, 'The file has no text to read.')
            : $this->parseDocument($text, $notes, $format);
    }

    /**
     * A PO typed in an email body (or any text that is not a file).
     */
    public function parseText(string $text, ?string $notes = null): ParsedCustomerPo
    {
        return trim($text) === ''
            ? ParsedCustomerPo::unreadable('text', 'The message has no PO text.')
            : $this->parseDocument($text, $notes, 'text');
    }

    /**
     * @param array{header: list<string>, sample_rows: list<list<string>>, preamble: list<list<string>>} $peek
     * @param Closure(array<string, mixed>, list<string>): (list<array<string, string>>|null) $records
     * @param array<string, string>|null $override
     */
    private function parseTable(
        string $format,
        array $peek,
        Closure $records,
        ?Organization $buyer,
        ?string $notes,
        ?array $override
    ): ParsedCustomerPo {
        $fingerprint = $this->fingerprint($peek['header']);
        $layout = $override === null ? $this->findLayout($buyer, $fingerprint) : null;
        $header = [];
        $askedModel = false;

        if ($override !== null) {
            $proposed = $override;
            $skipPatterns = [];
        } elseif ($layout !== null) {
            $proposed = (array) $layout->mapping;
            $skipPatterns = (array) ($layout->configuration['skip_row_patterns'] ?? []);
        } else {
            $header = $this->ask(new CustomerPoColumnMapAgent(), $this->tablePrompt($peek, $notes));
            $proposed = is_array($header['mapping'] ?? null) ? $header['mapping'] : [];
            $skipPatterns = is_array($header['skip_row_patterns'] ?? null) ? $header['skip_row_patterns'] : [];
            $askedModel = true;
        }

        $mapping = $this->validMapping($proposed, $peek['header']);

        if ($mapping === null) {
            return new ParsedCustomerPo(
                status: CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL,
                format: $format,
                warnings: [
                    'Could not tell which column holds the quantity and which identifies the item. Columns: '
                    . implode(', ', $peek['header']) . '.',
                ],
                columnMap: $proposed,
            );
        }

        if (! $askedModel && ($peek['preamble'] !== [] || Str::trimToNull($notes) !== null)) {
            $header = $this->ask(
                new CustomerPoDocumentAgent(),
                $this->documentPrompt($this->tsv($peek['preamble']), $notes)
            );
        }

        $rows = $records($mapping, array_map('strval', $skipPatterns));

        if ($rows === null) {
            return new ParsedCustomerPo(
                status: CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL,
                format: $format,
                warnings: ['The file has no row with the mapped column headers.'],
                columnMap: $mapping,
            );
        }

        $lines = $this->linesFromRows($rows, $mapping, array_map('strval', $skipPatterns));
        $problem = $this->unreadableReason($lines);

        if ($problem !== null) {
            return ParsedCustomerPo::fromHeader(
                CustomerPoParseStatusEnum::UNREADABLE,
                $format,
                $header,
                $lines,
                [$problem],
                $mapping,
            );
        }

        $warnings = $this->mapWarnings($lines, $mapping);

        if ($askedModel && $warnings !== []) {
            return ParsedCustomerPo::fromHeader(
                CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL,
                $format,
                $header,
                $lines,
                $warnings,
                $mapping,
            );
        }

        if ($askedModel || $override !== null) {
            $layout = $this->saveLayout(
                $buyer,
                $fingerprint,
                $peek['header'],
                $mapping,
                $skipPatterns,
                $override !== null
            );
        }

        return ParsedCustomerPo::fromHeader(
            CustomerPoParseStatusEnum::PARSED,
            $format,
            $header,
            $lines,
            $warnings,
            $mapping,
            $layout?->getId(),
        );
    }

    /**
     * The PO is the first sheet with item lines; later sheets with the same columns continue it. What sits on
     * the sheets before it (a cover with the PO number) is read with its header.
     *
     * @param list<array{name: string, rows: list<list<string|null>>, partial: bool}> $sheets
     * @param array<string, string>|null $columnMap
     */
    private function parseWorkbook(
        string $format,
        array $sheets,
        ?Organization $buyer,
        ?string $notes,
        ?array $columnMap
    ): ParsedCustomerPo {
        $headers = new SplitHeaderRows($this->csv);
        $sheets = array_values(array_filter(
            array_map(
                static fn (array $sheet): array => [...$sheet, 'rows' => $headers->collapse($sheet['rows'])],
                $sheets
            ),
            static fn (array $sheet): bool => $sheet['rows'] !== [] || $sheet['partial']
        ));
        $unread = null;
        $above = [];
        $doubts = [];

        foreach (array_slice($sheets, 0, self::MAX_SHEETS_TRIED) as $index => $sheet) {
            if ($sheet['partial']) {
                $doubts[] = "Sheet \"{$sheet['name']}\" could not be read completely.";
            }

            if ($sheet['rows'] === []) {
                continue;
            }

            $peek = $this->csv->peekRows($sheet['rows'], self::SAMPLE_ROWS);
            $po = $this->parseSheet(
                $format,
                $sheet['rows'],
                [...$peek, 'preamble' => [...$above, ...$peek['preamble']]],
                array_slice($sheets, $index + 1),
                $buyer,
                $notes,
                $columnMap
            );

            if ($po->lines !== []) {
                $po = $index === 0 ? $po : $po->withWarnings(["The lines were read from sheet \"{$sheet['name']}\"."]);

                return $doubts === [] ? $po : $po->withWarnings($doubts, CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL);
            }

            if ($this->looksTabular($peek)) {
                $doubts[] = "Sheet \"{$sheet['name']}\" also looks like a table and could not be read.";
            }

            array_push($above, $peek['header'], ...$peek['sample_rows']);
            $unread ??= $po;
        }

        return $unread ?? ParsedCustomerPo::unreadable($format, 'The spreadsheet has no readable rows.');
    }

    /**
     * @param list<list<string|null>> $rows
     * @param array{header: list<string>, sample_rows: list<list<string>>, preamble: list<list<string>>} $peek
     * @param list<array{name: string, rows: list<list<string|null>>, partial: bool}> $later
     * @param array<string, string>|null $columnMap
     */
    private function parseSheet(
        string $format,
        array $rows,
        array $peek,
        array $later,
        ?Organization $buyer,
        ?string $notes,
        ?array $columnMap
    ): ParsedCustomerPo {
        $warnings = [];
        $doubtful = false;

        $po = $this->parseTable(
            $format,
            $peek,
            function (array $mapping, array $skipPatterns) use ($rows, $later, &$warnings, &$doubtful): ?array {
                $records = $this->csv->recordsUnderHeader($rows, $mapping);

                if ($records === null) {
                    return null;
                }

                [$records, $warnings, $doubtful] = $this->continuedOn(
                    $records,
                    $later,
                    $mapping,
                    $skipPatterns
                );

                return $records;
            },
            $buyer,
            $notes,
            $columnMap,
        );

        if ($po->lines === []) {
            return $po;
        }

        return $po->withWarnings($warnings, $doubtful ? CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL : null);
    }

    /**
     * An exact copy of a sheet is ignored. One that repeats only some products may be a copy or a continuation,
     * so it is left out and the PO waits for a person.
     *
     * @param list<array<string, string>> $records
     * @param list<array{name: string, rows: list<list<string|null>>, partial: bool}> $later
     * @param array<string, string> $mapping
     * @param list<string> $skipPatterns
     * @return array{0: list<array<string, string>>, 1: list<string>, 2: bool} records, warnings, whether to wait
     */
    private function continuedOn(
        array $records,
        array $later,
        array $mapping,
        array $skipPatterns
    ): array {
        $all = $records;
        $read = [$records];
        $items = $this->itemsIn($this->linesFromRows($records, $mapping, $skipPatterns));
        $warnings = [];
        $doubtful = false;

        foreach ($later as $sheet) {
            if ($sheet['partial']) {
                $warnings[] = "Sheet \"{$sheet['name']}\" could not be read completely.";
                $doubtful = true;
            }

            if ($sheet['rows'] === []) {
                continue;
            }

            $more = $this->csv->recordsUnderHeader($sheet['rows'], $mapping);

            if ($more === null) {
                $warnings[] = "Sheet \"{$sheet['name']}\" was not read: it does not have the same columns.";

                continue;
            }

            $more = $this->underColumns($more, $mapping);
            $lines = $this->linesFromRows($more, $mapping, $skipPatterns);

            if ($lines === [] || in_array($more, $read, true)) {
                continue;
            }

            $moreItems = $this->itemsIn($lines);

            if (array_intersect($moreItems, $items) !== []) {
                $warnings[] = "Sheet \"{$sheet['name']}\" repeats products of the PO: check whether it is a copy.";
                $doubtful = true;

                continue;
            }

            $warnings[] = "Lines were also read from sheet \"{$sheet['name']}\".";
            $read[] = $more;
            array_push($all, ...$more);
            array_push($items, ...$moreItems);
        }

        return [$all, $warnings, $doubtful];
    }

    /**
     * A sheet may spell a title "Qty" where the mapping says "QTY", and its values are looked up by exact name.
     *
     * @param list<array<string, string>> $records
     * @param array<string, string> $mapping
     * @return list<array<string, string>>
     */
    private function underColumns(array $records, array $mapping): array
    {
        $names = [];

        foreach ($mapping as $column) {
            $names[Str::lowerTrim($column)] = $column;
        }

        $rename = static fn (int|string $name): string => $names[Str::lowerTrim((string) $name)] ?? (string) $name;

        return array_map(
            static fn (array $record): array => array_combine(array_map($rename, array_keys($record)), $record),
            $records
        );
    }

    /**
     * What names each ordered product: its codes, or the description on a line with none. A line with no
     * quantity is left out, so a "Total" footer on two sheets is not a repeated product.
     *
     * @param list<ParsedCustomerPoLine> $lines
     * @return list<string>
     */
    private function itemsIn(array $lines): array
    {
        $items = [];
        $filled = static fn (?string $value): bool => ($value ?? '') !== '';

        foreach ($lines as $line) {
            if ($line->quantity === null) {
                continue;
            }

            $codes = array_filter(
                ['upc' => $line->upc, 'sku' => $line->sku, 'code' => $line->customerCode],
                $filled
            );

            foreach ($codes ?: array_filter(['description' => $line->description], $filled) as $field => $value) {
                $items[] = "{$field}:{$value}";
            }
        }

        return $items;
    }

    private function parseDocument(string $text, ?string $notes, string $format): ParsedCustomerPo
    {
        $header = [];
        $lines = [];

        foreach ($this->chunks($text) as $index => $chunk) {
            $answer = $this->ask(
                new CustomerPoDocumentAgent(),
                $this->documentPrompt($chunk, $index === 0 ? $notes : null)
            );

            if ($index === 0) {
                $header = $answer;
            }

            foreach ((array) ($answer['lines'] ?? []) as $line) {
                if (is_array($line)) {
                    $lines[] = $this->documentLine($line, count($lines) + 1);
                }
            }
        }

        return $this->documentPo($format, $header, $lines);
    }

    /**
     * @param array<string, mixed> $header
     * @param list<ParsedCustomerPoLine> $lines
     */
    private function documentPo(string $format, array $header, array $lines): ParsedCustomerPo
    {
        $problem = $this->unreadableReason($lines);

        return ParsedCustomerPo::fromHeader(
            $problem === null ? CustomerPoParseStatusEnum::PARSED : CustomerPoParseStatusEnum::UNREADABLE,
            $format,
            $header,
            $lines,
            $problem === null ? [] : [$problem],
        );
    }

    /**
     * A line as a model read it, from the document agent or the inbox classifier.
     *
     * @param array<string, mixed> $line
     */
    private function documentLine(array $line, int $position): ParsedCustomerPoLine
    {
        $quantity = $this->askedQuantity(is_numeric($line['quantity'] ?? null) ? (float) $line['quantity'] : null);

        return new ParsedCustomerPoLine(
            position: $position,
            raw: $line,
            upc: $this->cleanText($line['upc'] ?? null),
            sku: $this->cleanText($line['sku'] ?? null),
            customerCode: $this->cleanText($line['customer_code'] ?? null),
            description: $this->cleanText($line['description'] ?? null),
            quantity: $quantity,
            quantityUnit: $this->cleanText($line['quantity_unit'] ?? null),
            unitPrice: is_numeric($line['unit_price'] ?? null) ? (float) $line['unit_price'] : null,
            lineTotal: is_numeric($line['line_total'] ?? null) ? (float) $line['line_total'] : null,
            readable: $quantity !== null,
        );
    }

    /**
     * An order cannot hold a line of zero or less, so such a line waits for a person like one with no quantity.
     */
    private function askedQuantity(?float $quantity): ?float
    {
        return $quantity > 0 ? $quantity : null;
    }

    private function isDocument(string $bytes): bool
    {
        $mime = FilesystemServices::detectMimeTypeFromBytes($bytes);

        return $mime === 'application/pdf' || str_starts_with((string) $mime, 'image/');
    }

    /**
     * @param list<array<string, string>> $rows
     * @param array<string, string> $mapping
     * @param list<string> $skipPatterns
     * @return list<ParsedCustomerPoLine>
     */
    private function linesFromRows(array $rows, array $mapping, array $skipPatterns): array
    {
        $lines = [];

        foreach ($rows as $row) {
            $value = fn (string $field): ?string => isset($mapping[$field])
                ? $this->cleanText(FilesystemRowMapper::resolveText($mapping[$field], $row))
                : null;

            $quantityText = $value('quantity');
            $quantity = MappedCsvService::number($quantityText);
            $hasItemCode = array_any(self::ITEM_CODE_FIELDS, fn (string $field): bool => $value($field) !== null);

            if (! ($hasItemCode && $quantity !== null) && $this->isSkipped($row, $skipPatterns)) {
                continue;
            }

            $quantity = $this->askedQuantity($quantity);

            $identified = array_filter(self::IDENTIFIER_FIELDS, fn (string $field): bool => $value($field) !== null);

            if ($identified === [] && $quantityText === null) {
                continue;
            }

            $lines[] = new ParsedCustomerPoLine(
                position: count($lines) + 1,
                raw: $row,
                upc: $value('upc'),
                sku: $value('sku'),
                customerCode: $value('customer_code'),
                description: $value('description'),
                quantity: $quantity,
                quantityUnit: $value('quantity_unit'),
                unitPrice: MappedCsvService::number($value('unit_price')),
                lineTotal: MappedCsvService::number($value('line_total')),
                readable: $quantity !== null,
            );
        }

        return $lines;
    }

    /**
     * The map's columns as the file spells them, or null when it cannot identify both an item and a quantity.
     *
     * @param array<mixed> $proposed
     * @param list<string> $header
     * @return array<string, string>|null
     */
    private function validMapping(array $proposed, array $header): ?array
    {
        $byLowercase = [];
        foreach ($header as $column) {
            $byLowercase[Str::lowerTrim($column)] ??= $column;
        }

        $mapping = [];
        foreach (self::FIELDS as $field) {
            $named = is_string($proposed[$field] ?? null) ? Str::lowerTrim($proposed[$field]) : null;
            $column = $named !== null ? ($byLowercase[$named] ?? null) : null;

            if ($column !== null && $column !== '') {
                $mapping[$field] = $column;
            }
        }

        $identifies = array_intersect(self::IDENTIFIER_FIELDS, array_keys($mapping)) !== [];

        return isset($mapping['quantity']) && $identifies ? $mapping : null;
    }

    /**
     * What makes the map doubtful, read from the data itself.
     *
     * @param list<ParsedCustomerPoLine> $lines
     * @param array<string, string> $mapping
     * @return list<string>
     */
    private function mapWarnings(array $lines, array $mapping): array
    {
        $warnings = [];

        $upcs = array_values(array_filter(array_column($lines, 'upc')));
        if ($upcs !== [] && $this->rate($upcs, self::isValidGtin(...)) < self::CHECK_PASS_RATE) {
            $warnings[] = "Column \"{$mapping['upc']}\" was read as the barcode, "
                . 'but most of its values are not valid barcodes.';
        }

        $priced = array_values(array_filter(
            $lines,
            fn (ParsedCustomerPoLine $line): bool => $line->readable
                && $line->unitPrice !== null
                && $line->lineTotal !== null,
        ));

        if ($priced !== [] && $this->rate($priced, $this->totalAddsUp(...)) < self::CHECK_PASS_RATE) {
            $warnings[] = "Quantity × \"{$mapping['unit_price']}\" does not give "
                . "\"{$mapping['line_total']}\" on most lines: the quantity or price column may be the wrong one.";
        }

        return $warnings;
    }

    /**
     * "1 box - 3 items" at 3.14 totals 9.42: the price is per item and the label says how many items the line is.
     */
    private function totalAddsUp(ParsedCustomerPoLine $line): bool
    {
        $candidates = array_filter([$line->quantity, $line->unitsStatedInLabel()], is_numeric(...));

        return array_any($candidates, fn (float|int $units): bool => $line->totalIsFor((float) $units));
    }

    /**
     * @param list<ParsedCustomerPoLine> $lines
     */
    private function unreadableReason(array $lines): ?string
    {
        if ($lines === []) {
            return 'No item lines were found in the PO.';
        }

        $unreadable = count(array_filter($lines, fn (ParsedCustomerPoLine $line): bool => ! $line->readable));

        return $unreadable / count($lines) > self::MAX_UNREADABLE_RATE
            ? "{$unreadable} of " . count($lines) . ' lines have no readable quantity (formulas such as #VALUE!?). '
                . 'Ask for the file again with the values in it.'
            : null;
    }

    public static function isValidGtin(string $code): bool
    {
        if (preg_match('/^\d{8}$|^\d{12,14}$/', $code) !== 1) {
            return false;
        }

        $digits = array_map('intval', str_split($code));
        $check = array_pop($digits);
        $sum = 0;

        foreach (array_reverse($digits) as $index => $digit) {
            $sum += $digit * ($index % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === $check;
    }

    /**
     * @template T
     * @param list<T> $items
     * @param Closure(T): bool $passes
     */
    private function rate(array $items, Closure $passes): float
    {
        return count(array_filter($items, $passes)) / count($items);
    }

    /**
     * @param array<string, string> $row
     * @param list<string> $patterns
     */
    private function isSkipped(array $row, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            $pattern = Str::lowerTrim($pattern);

            foreach ($row as $cell) {
                if ($pattern !== '' && str_contains(Str::lowerTrim($cell), $pattern)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array{header: list<string>, sample_rows: list<list<string>>} $peek
     */
    private function looksTabular(array $peek): bool
    {
        $columns = count(array_filter($peek['header'], fn (string $cell): bool => $cell !== ''));
        $rowsWithColumns = array_filter($peek['sample_rows'], fn (array $row): bool => count($row) >= 3);

        return $columns >= 3 && count($rowsWithColumns) >= 1;
    }

    /**
     * @param array{header: list<string>, sample_rows: list<list<string>>, preamble: list<list<string>>} $peek
     */
    private function tablePrompt(array $peek, ?string $notes): string
    {
        return implode("\n\n", array_filter([
            $peek['preamble'] !== [] ? "Lines above the table:\n" . $this->tsv($peek['preamble']) : null,
            "Table header:\n" . implode("\t", $peek['header']),
            "Sample rows:\n" . $this->tsv($peek['sample_rows']),
            Str::trimToNull($notes) !== null ? "Email the PO came with:\n" . $notes : null,
        ]));
    }

    private function documentPrompt(string $document, ?string $notes): string
    {
        return implode("\n\n", array_filter([
            "Purchase order:\n" . $document,
            Str::trimToNull($notes) !== null ? "Email the PO came with:\n" . $notes : null,
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function ask(CustomerPoColumnMapAgent|CustomerPoDocumentAgent $agent, string $prompt): array
    {
        $agent->setConfigurationWithoutAgent($this->app, $this->seller);
        $response = $agent->promptWithConfig($prompt);

        $structured = $response instanceof StructuredAgentResponse ? $response->structured : null;

        return is_array($structured) ? $structured : [];
    }

    /**
     * @return list<string>
     */
    private function chunks(string $text): array
    {
        $chunks = [];
        $current = '';

        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if ($current !== '' && mb_strlen($current) + mb_strlen($line) > self::DOCUMENT_CHUNK_CHARS) {
                $chunks[] = $current;
                $current = '';
            }

            $current .= $line . "\n";
        }

        return trim($current) === '' ? $chunks : [...$chunks, $current];
    }

    /**
     * @param list<list<string>> $rows
     */
    private function tsv(array $rows): string
    {
        return implode("\n", array_map(fn (array $row): string => implode("\t", $row), $rows));
    }

    private function cleanText(mixed $value): ?string
    {
        return is_scalar($value) ? Str::trimToNull(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5)) : null;
    }

    /**
     * @param list<string> $header
     */
    private function fingerprint(array $header): string
    {
        return sha1(implode('|', array_map(fn (string $cell): string => Str::lowerTrim($cell), $header)));
    }

    private function layoutName(?Organization $buyer, string $fingerprint): string
    {
        return self::LAYOUT_NAME_PREFIX . ':' . ($buyer?->uuid ?? 'shared') . ':' . $fingerprint;
    }

    private function findLayout(?Organization $buyer, string $fingerprint): ?FilesystemMapper
    {
        $names = array_values(array_unique([
            $this->layoutName($buyer, $fingerprint),
            $this->layoutName(null, $fingerprint),
        ]));

        $layouts = FilesystemMapper::query()
            ->fromApp($this->app)
            ->fromCompany($this->seller)
            ->notDeleted()
            ->whereIn('name', $names)
            ->get()
            ->keyBy('name');

        return $layouts->get($names[0]) ?? $layouts->get($names[1] ?? '');
    }

    /**
     * @param list<string> $header
     * @param array<string, string> $mapping
     * @param array<mixed> $skipPatterns
     */
    private function saveLayout(
        ?Organization $buyer,
        string $fingerprint,
        array $header,
        array $mapping,
        array $skipPatterns,
        bool $confirmedByPerson
    ): FilesystemMapper {
        $name = $this->layoutName($buyer, $fingerprint);
        $configuration = [
            'fingerprint' => $fingerprint,
            'buyer_organizations_id' => $buyer?->getId(),
            'skip_row_patterns' => array_values(array_map('strval', $skipPatterns)),
            'confirmed_by_users_id' => $confirmedByPerson ? $this->user->getId() : null,
        ];

        $existing = FilesystemMapper::query()
            ->fromApp($this->app)
            ->fromCompany($this->seller)
            ->notDeleted()
            ->where('name', $name)
            ->first();

        if ($existing !== null) {
            return new UpdateFilesystemMapperAction(
                $existing,
                new FilesystemMapperUpdate(
                    app: $this->app,
                    branch: $this->seller->defaultBranch,
                    user: $this->user,
                    name: $name,
                    header: $header,
                    mapping: $mapping,
                    configuration: $configuration,
                ),
            )->execute();
        }

        return new CreateFilesystemMapperAction(
            new FilesystemMapperData(
                app: $this->app,
                branch: $this->seller->defaultBranch,
                user: $this->user,
                systemModule: SystemModulesRepository::getByModelName(SalesOrder::class, $this->app),
                name: $name,
                header: $header,
                mapping: $mapping,
                configuration: $configuration,
            ),
        )->execute();
    }
}
