<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Services;

use Baka\Support\Money;
use Baka\Support\Str;
use Baka\Users\Contracts\UserInterface;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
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
use Kanvas\Intelligence\Agents\Services\AgentProviderService;
use Kanvas\Intelligence\Agents\Support\StructuredRead;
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
use Throwable;

/**
 * Turns a customer's PO into header + lines, whatever its layout. A table (CSV, XLS, XLSX) is read by code
 * through a column map: the model proposes the map once per layout from a sample, the map is checked against
 * the data, and a map that passes is saved as a `FilesystemMapper` so the next PO in that layout needs no
 * model call for its lines; a table no column map can read is read whole by the document model. A PDF or a
 * picture is read by the accounting inbox's classifier, the same call that classifies it, never by a second
 * extractor. A PO typed as text goes to the document agent.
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
    /** 0, 0.00, .00 or the dash an accounting format prints for zero, with or without a currency sign. */
    private const string WRITTEN_ZERO = '/^[\p{Sc}\s()+-]*(?:[-–—]+|0+(?:[.,]0*)?|[.,]0+)[\p{Sc}\s()]*$/u';
    /** Each sheet with an unknown layout costs a model call, so only so many are tried. */
    private const int MAX_SHEETS_TRIED = 5;
    private const int COVER_ROWS = 100;
    private const int WHOLE_TABLE_TIMEOUT = 180;
    private const string TOTAL_TOLERANCE = '0.05';
    /** A shorter code passes the check digit by chance too often (a date, an order number) to prove a row. */
    private const int MIN_BARCODE_DIGITS = 12;
    private const string TOTAL_LABEL = '/^(?:(?:po|grand|order) )?total(?: amount| due)? *:? *\$? *[\d,.]*$/i';
    /** A quoted CSV field is one cell, its commas and tabs included; a tab-separated row is still split on tabs. */
    private const string CELL_PATTERN = '/ *"(?:[^"\t]++|"")*+" *(?=[\t,;|]|$)'
        . '|(?<![^,;|]) *"(?:[^"]++|"")*+" *(?=[,;|]|$)|[^\t,;|]+/';
    private const string LAYOUT_NAME_PREFIX = 'customer-po';
    // Raise it when the column map instructions change, so layouts saved without a person are read again.
    private const int LAYOUT_VERSION = 2;
    private const string PO_NUMBER_COLUMN = '/^\s*(?:p\.? ?o\.?|purchase order) ?(?:#|no\.?|num\.?|number)\s*$/i';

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
        $orders = $this->ordersIn($extracted);
        $first = $this->extractedOrder($orders[0], $format);

        return $first->withOthers(array_map(
            fn (array $order): ParsedCustomerPo => $this->extractedOrder($order, $format),
            array_slice($orders, 1)
        ));
    }

    /**
     * Pages of one PO reported apart are put back together by their PO number.
     *
     * @param array<string, mixed> $extracted
     * @return non-empty-list<array<string, mixed>>
     */
    private function ordersIn(array $extracted): array
    {
        $orders = [$extracted];

        foreach (array_filter((array) ($extracted['other_purchase_orders'] ?? []), is_array(...)) as $other) {
            $number = $this->cleanText($other['po_number'] ?? null);

            if ($number === null && (array) ($other['line_items'] ?? []) === []) {
                continue;
            }

            $same = $number === null ? null : array_find_key(
                $orders,
                fn (array $order): bool => $this->cleanText($order['po_number'] ?? null) === $number
                    && ! $this->namesAnotherBuyer($other, $order)
            );

            if ($same !== null) {
                $orders[$same] = $this->continuedBy($orders[$same], $other);

                continue;
            }

            $named = $this->cleanText($other['customer_name'] ?? null)
                ?? $this->cleanText($other['customer_email'] ?? null);
            $customer = $named === null ? $extracted : $other;
            $orders[] = [
                ...$other,
                'customer_name' => $customer['customer_name'] ?? null,
                'customer_email' => $customer['customer_email'] ?? null,
            ];
        }

        return $orders;
    }

    /**
     * A later page may carry what the first did not; nothing already read is replaced.
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $page
     * @return array<string, mixed>
     */
    private function continuedBy(array $order, array $page): array
    {
        foreach (['customer_name', 'customer_email', 'issue_date', 'notes'] as $field) {
            $order[$field] = $this->cleanText($order[$field] ?? null) ?? $page[$field] ?? null;
        }

        $order['ship_to'] = array_filter((array) ($order['ship_to'] ?? []), $this->cleanText(...))
            + array_filter((array) ($page['ship_to'] ?? []), $this->cleanText(...));

        $order['line_items'] = [...(array) ($order['line_items'] ?? []), ...(array) ($page['line_items'] ?? [])];

        return $order;
    }

    /**
     * @param array<string, mixed> $other
     * @param array<string, mixed> $order
     */
    private function namesAnotherBuyer(array $other, array $order): bool
    {
        return array_any(['customer_name', 'customer_email'], function (string $field) use ($other, $order): bool {
            $theirs = $this->cleanText($other[$field] ?? null);
            $ours = $this->cleanText($order[$field] ?? null);

            return $theirs !== null && $ours !== null && Str::lowerTrim($theirs) !== Str::lowerTrim($ours);
        });
    }

    /**
     * @param array<string, mixed> $extracted
     */
    private function extractedOrder(array $extracted, string $format): ParsedCustomerPo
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
            $sheets = $this->extractor->sheetRows($bytes, $format);
            [$po, $doubts] = $this->parseWorkbook(
                $format,
                $sheets,
                $buyer,
                $notes,
                $columnMap
            );
            $copies = array_column($sheets, 'rows');
            // An exact copy of a sheet is read once here too, or the reading could order its lines twice.
            $rows = array_merge(...array_intersect_key($copies, array_unique(array_map(serialize(...), $copies))));

            return $this->splitByPoNumber(
                $columnMap === null && $rows !== [] && $this->columnsFailed($po)
                    ? $this->readWholeTable(
                        $this->sheetText($rows),
                        $po,
                        $notes,
                        cut: array_any($sheets, static fn (array $sheet): bool => $sheet['partial'])
                    )
                    : $this->withDoubts($po, $doubts)
            );
        }

        if (in_array($format, self::DELIMITED_FORMATS, true)) {
            $peek = $this->csv->peek($bytes, self::SAMPLE_ROWS);

            if ($this->looksTabular($peek)) {
                $byColumns = $this->parseTable(
                    'csv',
                    $peek,
                    fn (array $mapping): ?array => $this->csv->rowsUnderHeader($bytes, $mapping),
                    $buyer,
                    $notes,
                    $columnMap,
                );

                return $this->splitByPoNumber(
                    $columnMap === null && $this->columnsFailed($byColumns)
                        ? $this->readWholeTable(
                            $this->joinQuotedLines($this->extractor->extractFrom($bytes, $format)),
                            $byColumns,
                            $notes
                        )
                        : $byColumns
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

        [$lines, $formNotes] = $this->askedLines(
            $this->linesFromRows($rows, $mapping, array_map('strval', $skipPatterns)),
            $mapping['quantity']
        );
        $problem = $this->unreadableTableReason($lines);

        if ($problem !== null) {
            return ParsedCustomerPo::fromHeader(
                CustomerPoParseStatusEnum::UNREADABLE,
                $format,
                $header,
                $lines,
                [$problem, ...$formNotes],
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
                [...$warnings, ...$formNotes],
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
            [...$warnings, ...$formNotes],
            $mapping,
            $layout?->getId(),
        );
    }

    /**
     * The PO is the first sheet with item lines; earlier ones are read with its header, later ones continue it.
     *
     * @param list<array{name: string, rows: list<list<string|null>>, partial: bool}> $sheets
     * @param array<string, string>|null $columnMap
     * @return array{0: ParsedCustomerPo, 1: list<string>} the PO, and why a person has to check it
     */
    private function parseWorkbook(
        string $format,
        array $sheets,
        ?Organization $buyer,
        ?string $notes,
        ?array $columnMap
    ): array {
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
            [$po, $sheetDoubts] = $this->parseSheet(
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

                return [$po, [...$doubts, ...$sheetDoubts]];
            }

            if ($headers->holdsItemTable($sheet['rows'])) {
                $doubts[] = "Sheet \"{$sheet['name']}\" also looks like a table and could not be read.";
            }

            $cover = $this->csv->peekRows($sheet['rows'], self::COVER_ROWS);
            $above = [...$above, ...$cover['preamble'], $cover['header'], ...$cover['sample_rows']];
            $unread ??= $po;
        }

        return [$unread ?? ParsedCustomerPo::unreadable($format, 'The spreadsheet has no readable rows.'), []];
    }

    /**
     * An order form lists the whole catalog: where most rows of a PO are empty or zero, those were not asked for.
     *
     * @param list<ParsedCustomerPoLine> $lines
     * @return array{0: list<ParsedCustomerPoLine>, 1: list<string>} the lines asked for, and what was left out
     */
    private function askedLines(array $lines, string $quantityColumn): array
    {
        $asked = [];
        $notes = [];

        foreach ($this->byPoNumber($lines) as $number => $order) {
            $filled = array_filter($order, function (ParsedCustomerPoLine $line) use ($quantityColumn): bool {
                $text = $this->cleanText(FilesystemRowMapper::resolveText($quantityColumn, $line->raw));

                // A written zero only: number() also reads "#DIV/0!" as zero.
                return $text !== null && preg_match(self::WRITTEN_ZERO, $text) !== 1;
            });
            $isForm = $filled !== [] && 1 - count($filled) / count($order) > self::MAX_UNREADABLE_RATE;

            if (! $isForm) {
                array_push($asked, ...$order);

                continue;
            }

            $leftOut = count($order) - count($filled);
            $ofPo = $number === '' ? '' : " of PO {$number}";
            $notes[] = "{$leftOut} rows{$ofPo} with no quantity were left out, as on an order form.";

            // A line above the first PO number may outlive every row that named it.
            $kept = $number === ''
                ? $filled
                : array_map(
                    static fn (ParsedCustomerPoLine $line): ParsedCustomerPoLine => $line->onPo((string) $number),
                    $filled
                );

            array_push($asked, ...array_values($kept));
        }

        return [$notes === [] ? $lines : $this->numbered($asked), $notes];
    }

    /**
     * @param list<ParsedCustomerPoLine> $lines
     * @return list<ParsedCustomerPoLine>
     */
    private function numbered(array $lines): array
    {
        return array_map(
            static fn (ParsedCustomerPoLine $line, int $index): ParsedCustomerPoLine => $line->atPosition($index + 1),
            $lines,
            array_keys($lines)
        );
    }

    /**
     * A table is unreadable only when every PO in it is; each is judged again once they are split.
     *
     * @param list<ParsedCustomerPoLine> $lines
     */
    private function unreadableTableReason(array $lines): ?string
    {
        $reasons = array_map($this->unreadableReason(...), array_values($this->byPoNumber($lines)));

        return in_array(null, $reasons, true) ? null : $this->unreadableReason($lines);
    }

    /**
     * Lines above the first PO number go with it.
     *
     * @param list<ParsedCustomerPoLine> $lines
     * @return array<string, list<ParsedCustomerPoLine>>
     */
    private function byPoNumber(array $lines): array
    {
        $first = array_find($lines, static fn (ParsedCustomerPoLine $line): bool => $line->poNumber !== null)
            ?->poNumber;
        $orders = [];

        foreach ($lines as $line) {
            $orders[$line->poNumber ?? $first ?? ''][] = $line;
        }

        return $orders;
    }

    /**
     * A table with a PO number column holds one order per number.
     */
    private function splitByPoNumber(ParsedCustomerPo $po): ParsedCustomerPo
    {
        if (! array_any($po->lines, static fn (ParsedCustomerPoLine $line): bool => $line->poNumber !== null)) {
            return $po;
        }

        $orders = $this->byPoNumber($po->lines);
        $split = [];

        foreach ($orders as $number => $lines) {
            $order = $po->forPoNumber((string) $number, $this->numbered($lines));
            $problem = count($orders) > 1 ? $this->unreadableReason($lines) : null;
            $split[] = $problem === null ? $order : $order->asUnreadable($problem);
        }

        return $split[0]->withOthers(array_slice($split, 1));
    }

    /**
     * A PO the columns read well is still made into an order, for a person to compare with the file.
     *
     * @param list<string> $doubts
     */
    private function withDoubts(ParsedCustomerPo $po, array $doubts): ParsedCustomerPo
    {
        if ($doubts === []) {
            return $po;
        }

        return $po->isParsed()
            ? $po->toBeCheckedByAPerson([...$po->warnings, ...$doubts], [])
            : $po->withWarnings($doubts);
    }

    /**
     * @param list<list<string|null>> $rows
     * @param array{header: list<string>, sample_rows: list<list<string>>, preamble: list<list<string>>} $peek
     * @param list<array{name: string, rows: list<list<string|null>>, partial: bool}> $later
     * @param array<string, string>|null $columnMap
     * @return array{0: ParsedCustomerPo, 1: list<string>}
     */
    private function parseSheet(
        string $format,
        array $rows,
        array $peek,
        array $later,
        ?Organization $buyer,
        ?string $notes,
        ?array $columnMap
    ): array {
        $warnings = [];
        $doubts = [];

        $po = $this->parseTable(
            $format,
            $peek,
            function (array $mapping, array $skipPatterns) use ($rows, $later, &$warnings, &$doubts): ?array {
                $records = $this->csv->recordsUnderHeader($rows, $mapping);

                if ($records === null) {
                    return null;
                }

                [$records, $warnings, $doubts] = $this->continuedOn(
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

        return $po->lines === [] ? [$po, []] : [$po->withWarnings($warnings), $doubts];
    }

    /**
     * An exact copy of a sheet is ignored; one repeating only some products is left out, with a doubt.
     *
     * @param list<array<string, string>> $records
     * @param list<array{name: string, rows: list<list<string|null>>, partial: bool}> $later
     * @param array<string, string> $mapping
     * @param list<string> $skipPatterns
     * @return array{0: list<array<string, string>>, 1: list<string>, 2: list<string>} records, warnings, doubts
     */
    private function continuedOn(
        array $records,
        array $later,
        array $mapping,
        array $skipPatterns
    ): array {
        $all = $records;
        $carried = null;
        $first = $this->linesFromRows(
            $records,
            $mapping,
            $skipPatterns,
            $carried
        );
        $items = $this->itemsIn($first);
        $numbers = array_filter(array_column($first, 'poNumber'));
        $read = [$this->sheetKey($first, array_values($numbers)[0] ?? null, $records)];
        $warnings = [];
        $doubts = [];

        foreach ($later as $sheet) {
            if ($sheet['partial']) {
                $doubts[] = "Sheet \"{$sheet['name']}\" could not be read completely.";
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
            $next = $carried;
            $lines = $this->linesFromRows(
                $more,
                $mapping,
                $skipPatterns,
                $next
            );

            if ($lines === []) {
                if ($next !== $carried) {
                    $carried = $next;
                    array_push($all, ...$more);
                }

                continue;
            }

            $seen = $this->sheetKey($this->linesFromRows($more, $mapping, $skipPatterns), $carried, $more);

            if (in_array($seen, $read, true)) {
                continue;
            }

            // Appended, an unfilled order form would outnumber the lines asked for and make the whole PO unreadable.
            $ownNumbers = array_filter(array_column($lines, 'poNumber'));
            if (array_diff($ownNumbers, $numbers) === []
                && ! array_any($lines, static fn (ParsedCustomerPoLine $line): bool => $line->readable)) {
                $doubts[] = "Sheet \"{$sheet['name']}\" has products with no quantity, so its lines were left out.";

                continue;
            }

            $moreItems = $this->itemsIn($lines);

            if (array_intersect($moreItems, $items) !== []) {
                $doubts[] = "Sheet \"{$sheet['name']}\" repeats products of the PO, so none of its lines were read: "
                    . 'check whether it is a copy.';

                continue;
            }

            // A sheet with PO numbers of its own is another order, not a continuation to tell a person about.
            if ($ownNumbers === [] || array_intersect($ownNumbers, $numbers) !== []) {
                $warnings[] = "Lines were also read from sheet \"{$sheet['name']}\".";
            }

            array_push($numbers, ...array_values($ownNumbers));
            $carried = $next;
            $read[] = $seen;
            array_push($all, ...$more);
            array_push($items, ...$moreItems);
        }

        return [$all, $warnings, $doubts];
    }

    /**
     * Rows with no number above them belong to another PO, so the same rows under two owners are not a copy.
     *
     * @param list<ParsedCustomerPoLine> $own the sheet's lines, read with no PO number carried in
     * @param list<array<string, mixed>> $rows
     * @return array{0: ?string, 1: list<array<string, mixed>>}
     */
    private function sheetKey(array $own, ?string $owner, array $rows): array
    {
        return [($own[0] ?? null)?->poNumber === null ? $owner : null, $rows];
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
     * Codes, or the description, of each line with a quantity, so a "Total" footer is not a product.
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
                $items[] = "{$line->poNumber}|{$field}:{$value}";
            }
        }

        return $items;
    }

    private function columnsFailed(ParsedCustomerPo $po): bool
    {
        return $po->status === CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL || $po->lines === [];
    }

    /**
     * For a layout with no usable column titles. A reading that does not agree with the file is kept for a person
     * to check.
     */
    private function readWholeTable(
        string $text,
        ParsedCustomerPo $byColumns,
        ?string $notes,
        bool $cut = false
    ): ParsedCustomerPo {
        try {
            $read = $this->parseDocument(
                $text,
                $notes,
                $byColumns->format,
                $this->readLong(...)
            );
        } catch (Throwable $e) {
            report($e);

            return $byColumns;
        }

        if (! $read->isParsed()) {
            return $byColumns;
        }

        $lines = array_map(
            fn (ParsedCustomerPoLine $line): ParsedCustomerPoLine => $this->withPrintedCodes($line, $text),
            $read->lines
        );
        $invented = $lines !== $read->lines;
        $read = $read->withLines($lines);
        $problems = $this->readingProblems(
            $read,
            $text,
            $notes,
            $cut
        );

        if ($invented) {
            $problems[] = 'Some item codes read are not in the file, so they were left out.';
        }

        return $problems === []
            ? $read
            : $read->toBeCheckedByAPerson($problems, array_keys($this->unprintedHeader($read, "{$text}\n{$notes}")));
    }

    /** A code that is not in the file is dropped: the ERP can be asked to import a UPC before anyone reviews. */
    private function withPrintedCodes(ParsedCustomerPoLine $line, string $text): ParsedCustomerPoLine
    {
        $unprinted = array_filter(
            ['upc' => $line->upc, 'sku' => $line->sku, 'customer_code' => $line->customerCode],
            static fn (?string $code): bool => $code !== null
                && ! Str::contains($text, Str::squish($code), ignoreCase: true)
        );

        return $unprinted === []
            ? $line
            : ParsedCustomerPoLine::fromArray([...$line->toArray(), ...array_fill_keys(array_keys($unprinted), null)]);
    }

    /**
     * @return array<string, string> what was read for each header field whose value is not in the file
     */
    private function unprintedHeader(ParsedCustomerPo $po, string $source): array
    {
        $identity = array_filter([
            'poNumber' => $po->poNumber,
            'buyerEmail' => $po->buyerEmail,
            'buyerName' => $po->buyerName ?? $po->shipTo['name'] ?? null,
        ]);

        return array_filter(
            $identity,
            static fn (string $value): bool => ! Str::contains($source, Str::squish($value), ignoreCase: true)
        );
    }

    /**
     * What shows a line was skipped or misread. With no printed total, only a barcode on every line proves none
     * was skipped.
     *
     * @return list<string>
     */
    private function readingProblems(
        ParsedCustomerPo $po,
        string $text,
        ?string $notes,
        bool $cut
    ): array {
        $problems = $this->mapWarnings(
            $po->lines,
            ['upc' => 'UPC', 'unit_price' => 'unit price', 'line_total' => 'line total'],
            totalsPassRate: 1.0
        );

        $totals = array_column($po->lines, 'lineTotal');
        $totalled = array_any($totals, static fn (?float $total): bool => $total !== null);

        foreach (['unitPrice' => 'unit price', 'lineTotal' => 'line total'] as $field => $name) {
            $missing = count(array_keys(array_column($po->lines, $field), null, true));
            $expected = $missing < count($po->lines) || ($field === 'unitPrice' && $totalled);

            if ($missing > 0 && $expected) {
                $problems[] = "{$missing} of the lines have no {$name}, so they cannot be checked.";
            }
        }

        [$barcodeRows, $unread] = $this->barcodeRows($po->lines, $text);

        if ($unread > 0) {
            $problems[] = "The file has {$barcodeRows} rows with a barcode, "
                . "but {$unread} of them were not read as they are written.";
        }

        $names = ['poNumber' => 'PO number', 'buyerEmail' => 'buyer email', 'buyerName' => 'buyer name'];

        foreach ($this->unprintedHeader($po, "{$text}\n{$notes}") as $field => $value) {
            $problems[] = "The {$names[$field]} read, {$value}, is not in the file.";
        }

        $complete = $po->statedTotal !== null && ! in_array(null, $totals, true);
        $proven = $complete && $this->isPrintedAsTotal($po->statedTotal, $text);

        if ($cut) {
            $problems[] = 'The file is longer than what is read, so the lines past that point would be missed.';
        }

        if (! $proven && $barcodeRows !== count($po->lines)) {
            $problems[] = 'Nothing shows that every line was read: there is no total to compare the lines with.';
        }

        if ($complete) {
            $sum = Money::sum(...$totals);

            if ($sum->minus(Money::of($po->statedTotal))->abs()->isGreaterThan(self::TOTAL_TOLERANCE)) {
                $problems[] = "The lines read add up to {$sum}, but the PO's total is {$po->statedTotal}.";
            }
        }

        return $problems;
    }

    /**
     * @param list<ParsedCustomerPoLine> $lines
     * @return array{0: int, 1: int} the file's rows with a barcode, and how many of them no line was read from
     */
    private function barcodeRows(array $lines, string $text): array
    {
        $linesByCode = [];

        foreach ($lines as $index => $line) {
            foreach (array_filter([$line->upc, $line->sku, $line->customerCode]) as $code) {
                $linesByCode[$code][$index] = $index;
            }
        }

        $candidates = [];

        foreach (preg_split('/\R/', $text) ?: [] as $row) {
            $barcodes = $this->barcodesIn($row);

            if ($barcodes !== []) {
                $printed = $this->numbersIn($row);
                $candidates[] = array_values(array_filter(
                    array_merge(
                        ...array_values(array_map(fn (string $code): array => $linesByCode[$code] ?? [], $barcodes))
                    ),
                    fn (int $index): bool => $this->isPrintedIn($lines[$index], $printed)
                ));
            }
        }

        $rowOfLine = [];

        foreach (array_keys($candidates) as $row) {
            $tried = [];
            $this->claimLine(
                $row,
                $candidates,
                $rowOfLine,
                $tried
            );
        }

        return [count($candidates), count($candidates) - count($rowOfLine)];
    }

    /** @return list<string> the cells of the row that are a barcode */
    private function barcodesIn(string $row): array
    {
        preg_match_all(self::CELL_PATTERN, $row, $found);
        // A cell with an unpaired quote is a piece of a longer one, so what it holds is no cell of the row.
        $whole = array_filter($found[0], static fn (string $cell): bool => substr_count($cell, '"') % 2 === 0);

        return array_values(array_filter(
            array_map(static fn (string $cell): string => trim($cell, ' "\'='), $whole),
            static fn (string $cell): bool => strlen($cell) >= self::MIN_BARCODE_DIGITS && self::isValidGtin($cell)
        ));
    }

    /**
     * A tab-separated row is split on tabs only, so "1,000" is a thousand there and never a 1.
     *
     * @return list<string> as written, without the thousands separators
     */
    private function numbersIn(string $row): array
    {
        preg_match_all('/\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d*\.?\d+/', implode("\t", $this->cellsIn($row)), $found);

        return str_replace(',', '', $found[0]);
    }

    /** @return list<string> */
    private function cellsIn(string $row): array
    {
        if (str_contains($row, "\t")) {
            return explode("\t", $row);
        }

        preg_match_all(self::CELL_PATTERN, $row, $found);

        return $found[0];
    }

    /** Only a cell labelled as the total counts: a subtotal or a product named "Total ..." does not. */
    private function isPrintedAsTotal(float $total, string $text): bool
    {
        return array_any(
            preg_split('/\R/', $text) ?: [],
            fn (string $row): bool => array_any(
                $this->cellsIn($row),
                static fn (string $cell): bool => preg_match(self::TOTAL_LABEL, trim($cell, ' "\'=')) === 1
            )
                && $this->barcodesIn($row) === []
                && $this->isPrinted($total, $this->numbersIn($row))
        );
    }

    /** @param list<string> $numbers */
    private function isPrinted(float $value, array $numbers): bool
    {
        $wanted = Money::of($value);

        return array_any($numbers, static fn (string $number): bool => $wanted->isEqualTo(Money::of($number)));
    }

    /**
     * With no column titles only the way a number is written tells a count from a price: "2" and "5.00".
     *
     * @param list<string> $numbers
     */
    private function isPrintedIn(ParsedCustomerPoLine $line, array $numbers): bool
    {
        $amounts = array_filter($numbers, static fn (string $number): bool => str_contains($number, '.'));
        $counts = array_diff($numbers, $amounts);

        return ($line->quantity === null || $this->isPrinted($line->quantity, $counts))
            && ($line->unitPrice === null || $this->isPrinted($line->unitPrice, $amounts))
            && ($line->lineTotal === null || $this->isPrinted($line->lineTotal, $numbers));
    }

    /**
     * Gives the row a line of its own, moving earlier rows to other lines when that is what it takes.
     *
     * @param list<list<int>> $candidates
     * @param array<int, int> $rowOfLine
     * @param array<int, bool> $tried
     */
    private function claimLine(
        int $row,
        array $candidates,
        array &$rowOfLine,
        array &$tried
    ): bool {
        foreach ($candidates[$row] as $line) {
            if (isset($tried[$line])) {
                continue;
            }

            $tried[$line] = true;

            $free = ! isset($rowOfLine[$line]) || $this->claimLine(
                $rowOfLine[$line],
                $candidates,
                $rowOfLine,
                $tried
            );

            if ($free) {
                $rowOfLine[$line] = $row;

                return true;
            }
        }

        return false;
    }

    /** A quoted CSV value written over several lines is one row. A match that takes in a barcode line is not one. */
    private function joinQuotedLines(string $text): string
    {
        return preg_replace_callback(
            '/(?<![^,;\t\r\n])"(?:[^"]|"")*+"(?![^,;\t\r\n])/',
            static fn (array $value): string => preg_match('/\R.*\d{' . self::MIN_BARCODE_DIGITS . '}/', $value[0]) === 1
                ? $value[0]
                : preg_replace('/\R/', ' ', $value[0]),
            $text
        ) ?? $text;
    }

    /**
     * Columns empty in every row are dropped: a layout of merged cells pads each value with dozens of them.
     *
     * @param list<list<string|null>> $rows
     */
    private function sheetText(array $rows): string
    {
        $used = [];

        foreach ($rows as $row) {
            foreach ($row as $column => $cell) {
                if (trim((string) $cell) !== '') {
                    $used[$column] = true;
                }
            }
        }

        ksort($used);

        $compact = array_map(
            fn (array $row): array => array_map(
                fn (int $column): string => Str::squish((string) ($row[$column] ?? '')),
                array_keys($used)
            ),
            $rows
        );

        return $this->tsv(array_values(array_filter($compact, fn (array $row): bool => implode('', $row) !== '')));
    }

    /**
     * @param (Closure(string): array<string, mixed>)|null $reader
     */
    private function parseDocument(
        string $text,
        ?string $notes,
        string $format,
        ?Closure $reader = null
    ): ParsedCustomerPo {
        $reader ??= fn (string $prompt): array => $this->ask(new CustomerPoDocumentAgent(), $prompt);
        $header = [];
        $lines = [];
        $total = null;

        foreach ($this->chunks($text) as $index => $chunk) {
            $answer = $reader($this->documentPrompt($chunk, $index === 0 ? $notes : null));

            // A later chunk may report a page subtotal: the document's total is the largest one.
            if (is_numeric($answer['po_total'] ?? null)) {
                $total = max((float) $answer['po_total'], $total ?? 0.0);
            }

            if ($index === 0) {
                $header = $answer;
            }

            foreach ((array) ($answer['lines'] ?? []) as $line) {
                if (is_array($line)) {
                    $lines[] = $this->documentLine($line, count($lines) + 1);
                }
            }
        }

        return $this->documentPo($format, [...$header, 'po_total' => $total], $lines);
    }

    /**
     * Every line of a long PO in one answer: the reader with an output limit, never a plain prompt.
     *
     * @return array<string, mixed>
     */
    private function readLong(string $prompt): array
    {
        $agent = new CustomerPoDocumentAgent();
        $agent->setConfigurationWithoutAgent($this->app, $this->seller);

        return (array) StructuredRead::of(fn (JsonSchema $schema): array => $agent->schema($schema), $this->app)
            ->promptOn(
                $agent->pickedLlm() ?? AgentProviderService::documentReadLlm($this->app),
                $agent->instructions() . "\n\n" . $prompt,
                timeout: self::WHOLE_TABLE_TIMEOUT
            )
            ->structured;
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
     * A number with a digit, or one word alone on its row; a note or a total is neither.
     *
     * @param array<string, mixed> $row
     */
    private function headsAPoBlock(string $cell, array $row): bool
    {
        if (stripos($cell, 'total') !== false) {
            return false;
        }

        return preg_match('/\d/', $cell) === 1
            || (preg_match('/^[^\s:]+$/', $cell) === 1 && count(array_filter($row, $this->cleanText(...))) === 1);
    }

    /**
     * @param list<array<string, string>> $rows
     * @param array<string, string> $mapping
     * @param list<string> $skipPatterns
     * @param string|null $poNumber the one carried in from above; a blank PO cell repeats the last one
     * @return list<ParsedCustomerPoLine>
     */
    private function linesFromRows(
        array $rows,
        array $mapping,
        array $skipPatterns,
        ?string &$poNumber = null
    ): array {
        $lines = [];
        // A printed report repeats its column titles on every page, with the page's header and footer between.
        // With no code column a row of words could be a product of its own, so nothing is merged or dropped.
        $paged = array_intersect(self::ITEM_CODE_FIELDS, array_keys($mapping)) !== []
            && array_any($rows, fn (array $row): bool => $this->repeatsTheTitle($row, $mapping['quantity']));

        foreach ($rows as $row) {
            $poColumn = array_find(
                array_keys($row),
                static fn (int|string $name): bool => preg_match(self::PO_NUMBER_COLUMN, (string) $name) === 1
            );
            $numberCell = $poColumn === null ? null : $this->cleanText($row[$poColumn]);

            // Read before the filters: such a row may head a block.
            if ($numberCell !== null && $this->headsAPoBlock($numberCell, $row)) {
                $poNumber = $numberCell;
            }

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

            if ($paged) {
                $description = $value('description');
                $last = array_key_last($lines);

                // Under an item, a row with only words is the rest of its description (a colour, a size).
                if ($last !== null && $description !== null && ! $hasItemCode && $quantityText === null
                    && $value('unit_price') === null && $value('line_total') === null
                    && $lines[$last]->poNumber === ($numberCell ?? $poNumber)) {
                    $lines[$last] = $lines[$last]->alsoDescribedAs($description);

                    continue;
                }

                // A page title or a date sits in the code column as several words; a code is one.
                $isOneWord = fn (string $field): bool => preg_match('/^\S+$/', (string) $value($field)) === 1;
                $isPageText = $quantityText === null && $description === null
                    && ! array_any(self::ITEM_CODE_FIELDS, $isOneWord);

                if ($identified === [] || $isPageText || $this->repeatsTheTitle($row, $mapping['quantity'])) {
                    continue;
                }
            }

            // An item row's PO number counts whatever it looks like.
            $poNumber = $numberCell ?? $poNumber;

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
                poNumber: $poNumber,
            );
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function repeatsTheTitle(array $row, string $column): bool
    {
        return Str::lowerTrim((string) FilesystemRowMapper::resolveText($column, $row)) === Str::lowerTrim($column);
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
    private function mapWarnings(array $lines, array $mapping, float $totalsPassRate = self::CHECK_PASS_RATE): array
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

        if ($priced !== [] && $this->rate($priced, $this->totalAddsUp(...)) < $totalsPassRate) {
            $warnings[] = "Quantity × \"{$mapping['unit_price']}\" does not give \"{$mapping['line_total']}\" "
                . 'on every line: the quantity or price may have been read from the wrong place.';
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
            ? "{$unreadable} of " . count($lines) . ' lines have no readable quantity (empty, zero, or a formula '
                . 'such as #VALUE!). Ask for the file again with the quantities in it.'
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
            $this->supplierNote(),
            $peek['preamble'] !== [] ? "Lines above the table:\n" . $this->tsv($peek['preamble']) : null,
            "Table header:\n" . implode("\t", $peek['header']),
            "Sample rows:\n" . $this->tsv($peek['sample_rows']),
            Str::trimToNull($notes) !== null ? "Email the PO came with:\n" . $notes : null,
        ]));
    }

    private function documentPrompt(string $document, ?string $notes): string
    {
        return implode("\n\n", array_filter([
            $this->supplierNote(),
            "Purchase order:\n" . $document,
            Str::trimToNull($notes) !== null ? "Email the PO came with:\n" . $notes : null,
        ]));
    }

    /** A spreadsheet often prints supplier and buyer side by side with no titles. */
    private function supplierNote(): string
    {
        return "The supplier this PO is addressed to is {$this->seller->name}, possibly printed under a parent or "
            . 'distributor name. It is never the buyer.';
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
            ->filter(fn (FilesystemMapper $layout): bool => $this->isCurrentLayout($layout))
            ->keyBy('name');

        return $layouts->get($names[0]) ?? $layouts->get($names[1] ?? '');
    }

    private function isCurrentLayout(FilesystemMapper $layout): bool
    {
        return ($layout->configuration['confirmed_by_users_id'] ?? null) !== null
            || ($layout->configuration['version'] ?? null) === self::LAYOUT_VERSION;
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
            'version' => self::LAYOUT_VERSION,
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
