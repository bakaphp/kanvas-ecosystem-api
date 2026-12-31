<?php

declare(strict_types=1);

namespace Kanvas\Inventory\Products\Actions;

use Baka\Support\Str;
use Baka\Validations\Date;
use Illuminate\Http\UploadedFile;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Filesystem\Models\FilesystemImports;
use Kanvas\Filesystem\Services\CsvReaderService;
use Kanvas\Filesystem\Services\FilesystemRowMapper;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Inventory\Channels\Models\Channels;
use Kanvas\Inventory\Importer\Jobs\ProductImporterJob;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\ProductsTypes\Actions\ResolveProductTypeAction;
use Kanvas\Inventory\ProductsTypes\Models\ProductsTypes;
use Kanvas\Inventory\ProductsTypes\Repositories\ProductsTypesRepository;
use Kanvas\Inventory\Warehouses\Models\Warehouses;
use Kanvas\Social\Tags\Models\Tag;
use RuntimeException;
use Throwable;

class ImportProductFromFilesystemAction
{
    /**
     * Mapper keys that live on a CSV row but mean something different once the
     * row becomes a variant — `variant_name` is the variant's `name`, and
     * `variant_tags` its `tags` (product-level tags come from `product_tags`).
     */
    private const array VARIANT_KEY_ALIASES = [
        'variant_name' => 'name',
        'variant_tags' => 'tags',
    ];

    /**
     * The row keys this importer reads, as the admin offers them when a mapper is built. They are
     * copied into the Products system module's `fields` by EnableProductImportModuleAction, so a change
     * here reaches the admin only through a new migration that runs that action again.
     */
    public const array MAPPER_FIELDS = [
        'product_name' => ['required' => true],
        'sku' => ['required' => true],
        'price' => ['required' => true],
        'handler' => ['required' => false],
        'product_description' => ['required' => false],
        'product_slug' => ['required' => false],
        'variant_name' => ['required' => false],
        'description' => ['required' => false],
        'slug' => ['required' => false],
        'discounted_price' => ['required' => false],
        'quantity' => ['required' => false],
        'weight' => ['required' => false],
        'is_published' => ['required' => false],
        'status' => ['required' => false],
        'categories' => ['required' => false],
        'product_tags' => ['required' => false],
        'variant_tags' => ['required' => false],
        'files' => ['required' => false],
        'product_files' => ['required' => false],
        'warehouses' => ['required' => false],
        'attributes' => ['required' => false],
    ];

    public function __construct(
        public FilesystemImports $filesystemImports,
        protected ?FilesystemServices $filesystemService = null,
    ) {
    }

    public function execute(): void
    {
        // Stream the CSV → apply the mapper row-by-row → emit each completed
        // product (with its variants embedded) as a single JSONL line. The
        // worker (ProductImporterJob) then streams the JSONL via
        // AbstractImporterJob::iterateImporterRows() — neither this action
        // nor the worker materializes the full payload in memory.
        //
        // Assumption: the CSV is sorted by handler (product_name when no handler
        // is mapped) so all variants of a product are contiguous. We detect
        // violations and fail with a clear error rather than silently producing
        // duplicate products.
        $jsonlPath = $this->streamCsvToJsonl();

        try {
            $jsonlFilesystem = $this->uploadJsonl($jsonlPath);
        } finally {
            if (file_exists($jsonlPath)) {
                @unlink($jsonlPath);
            }
        }

        $extra = is_array($this->filesystemImports->extra) ? $this->filesystemImports->extra : [];
        $extra['streamable_filesystem_id'] = $jsonlFilesystem->getId();
        $this->filesystemImports->extra = $extra;
        $this->filesystemImports->saveOrFail();

        ProductImporterJob::dispatch(
            $this->filesystemImports->uuid,
            [],
            $this->filesystemImports->companiesBranches,
            $this->filesystemImports->user,
            $this->filesystemImports->regions,
            $this->filesystemImports->app,
            $this->filesystemImports,
        );
    }

    private function streamCsvToJsonl(): string
    {
        $csvPath = $this->getFilePath($this->filesystemImports->filesystem);
        $jsonlPath = sys_get_temp_dir() . '/transformed-' . $this->filesystemImports->uuid . '.jsonl';

        $this->streamCsvFileToJsonlFile($csvPath, $jsonlPath);

        return $jsonlPath;
    }

    /**
     * The pure transformation: read a local CSV, write a local JSONL with one
     * fully-formed product per line. Public so unit tests can exercise the
     * variant-grouping and sorted-assumption logic without needing S3 / DB
     * round-trips. The action's execute() wraps this with the I/O
     * orchestration (S3 download/upload, FilesystemImports update, dispatch).
     *
     * `$productType` is normally resolved from `configuration.product_type_id`
     * inside this method, but unit tests can pass a stub instance to bypass
     * the DB lookup that the resolver would do.
     */
    public function streamCsvFileToJsonlFile(
        string $csvPath,
        string $jsonlPath,
        ?ProductsTypes $productType = null
    ): void {
        $reader = CsvReaderService::fromPath($csvPath);
        $reader->setHeaderOffset(0);
        $headers = array_map('trim', $reader->getHeader());

        $out = @fopen($jsonlPath, 'w');
        if ($out === false) {
            throw new RuntimeException('Could not open temp JSONL file for transformed import: ' . $jsonlPath);
        }

        $inline = $this->filesystemImports->filesystem_mapper_id === null
            ? ($this->filesystemImports->extra['inline_product_import'] ?? null)
            : null;
        $modelName = $inline !== null ? Products::class : $this->filesystemImports->filesystemMapper->systemModule->model_name;
        $mapping = $inline['mapping'] ?? $this->filesystemImports->filesystemMapper->mapping;
        /** @var array<string, mixed> $configuration */
        $configuration = $inline['configuration'] ?? (is_array($this->filesystemImports->filesystemMapper->configuration)
            ? $this->filesystemImports->filesystemMapper->configuration
            : []);
        $extra = is_array($this->filesystemImports->extra) ? $this->filesystemImports->extra : [];
        // A scheduled import passes its own channel per run, so one mapper can serve many rooftops.
        $channelsId = $extra['channels_id'] ?? $configuration['channels_id'] ?? null;

        try {
            $productType ??= $this->resolveProductType($configuration);
            $emittedHandlers = [];
            $currentHandler = null;
            $currentVariants = [];

            foreach ($reader->getRecords($headers) as $record) {
                $record['extra'] = $this->filesystemImports->extra;
                $variant = $this->mapper($mapping, $record);
                if (is_string($variant['weight'] ?? null)) {
                    $variant['weight'] = Str::trimToNull($variant['weight']);
                }
                if ($inline !== null) {
                    $variant = $this->dropBlankValues($variant);
                    $variant['keep_stored_stock'] = true;
                    $this->validateInlineVariant($variant, $configuration);
                }

                if ($channelsId !== null) {
                    // Without warehouses_id the channel lands on the company's default warehouse, and
                    // without is_published a re-import unpublishes the row. Both are only sent when the
                    // mapping sets them, so older mappings keep producing the same row.
                    $variant['channels'] = [
                        array_filter(
                            [
                                'channels_id' => $channelsId,
                                'warehouses_id' => $variant['warehouses'][0]['id'] ?? null,
                                'price' => $inline !== null && ! isset($variant['price'])
                                    ? null
                                    : $this->cleanPrice($variant['price'] ?? 0.0),
                                'discounted_price' => $this->cleanPrice($variant['discounted_price'] ?? 0.0),
                                'is_published' => $variant['is_published'] ?? null,
                            ],
                            fn ($value) => $value !== null
                        ),
                    ];
                    if ($inline !== null && ! ($variant['is_published'] ?? true)) {
                        unset($variant['is_published']);
                    }
                }

                // handler is optional: rows without one group by product name, so a user-facing
                // CSV doesn't need a technical column that just repeats the name.
                $handler = Str::trimmedStringOrNull($variant['handler'] ?? null)
                    ?? (string) ($variant['product_name'] ?? '');

                if ($handler !== $currentHandler) {
                    if ($currentHandler !== null) {
                        $this->emitProductIfNeeded(
                            $out,
                            $modelName,
                            $currentVariants,
                            $productType
                        );
                        $emittedHandlers[$currentHandler] = true;
                    }

                    if (isset($emittedHandlers[$handler])) {
                        throw new RuntimeException(sprintf(
                            'CSV rows must be grouped by handler (or product name when no handler is mapped) for streaming import. '
                            . "Found out-of-order product '%s' after it was already emitted. "
                            . 'Please sort the CSV so all rows of the same product are together before uploading.',
                            $handler,
                        ));
                    }

                    $currentHandler = $handler;
                    $currentVariants = [];
                }

                $currentVariants[] = $variant;
            }

            if ($currentHandler !== null) {
                $this->emitProductIfNeeded(
                    $out,
                    $modelName,
                    $currentVariants,
                    $productType
                );
            }
        } catch (Throwable $e) {
            fclose($out);
            if (file_exists($jsonlPath)) {
                @unlink($jsonlPath);
            }

            throw $e;
        }

        fclose($out);
    }

    /**
     * @param resource $out
     * @param array<int, array<array-key, mixed>> $variants
     */
    private function emitProductIfNeeded(
        $out,
        string $modelName,
        array $variants,
        ProductsTypes $productType
    ): void {
        if ($modelName !== Products::class || $variants === []) {
            return;
        }

        $product = $this->buildProductFromVariants($variants, $productType);
        fwrite($out, json_encode($product, JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * @param array<int, array<array-key, mixed>> $variants
     * @return array<string, mixed>
     */
    private function buildProductFromVariants(array $variants, ProductsTypes $productType): array
    {
        $productAttributes = [];
        $productTags = [];
        $productFiles = [];
        foreach ($variants as $variant) {
            // Union rather than reading row 0 only: a tag set is order-free, so
            // this also covers CSVs that repeat the product columns on every
            // variant row, and collapses to row 0 when they don't.
            foreach (Tag::normalizeNames($variant['product_tags'] ?? []) as $tag) {
                $productTags[(string) $tag] = $tag;
            }

            // Keyed by url so a CSV that repeats the photo column on every variant row
            // doesn't download the same image once per row.
            foreach ($this->fileList($variant['product_files'] ?? null) as $file) {
                $productFiles[$file['url']] = $file;
            }

            if (! isset($variant['attributes']) || ! is_array($variant['attributes'])) {
                continue;
            }

            foreach ($variant['attributes'] as $attrName => $attrValue) {
                if (isset($attrValue['fromProduct']) && $attrValue['fromProduct'] === true) {
                    $productAttributes[$attrName] = $attrValue;
                }
            }
        }

        return [
            'name' => $variants[0]['product_name'],
            'description' => $variants[0]['product_description'] ?? '',
            'slug' => $variants[0]['product_slug'] ?? Str::slug((string) $variants[0]['product_name']),
            'sku' => $variants[0]['sku'],
            'status' => $variants[0]['status'] ?? null,
            'customFields' => [],
            'categories' => $variants[0]['categories'] ?? [],
            'tags' => array_values($productTags),
            'files' => array_values($productFiles),
            'variants' => $variants,
            'attributes' => $productAttributes,
            'price' => 0.0,
            'productType' => [
                'id' => $productType->id,
                'name' => $productType->name,
                'weight' => $productType->weight,
            ],
        ];
    }

    /**
     * A mapped file column is already `[{url, name}, ...]`; anything without a url is dropped.
     *
     * @return list<array{url: string, name: string}>
     */
    private function fileList(mixed $files): array
    {
        if (! is_array($files)) {
            return [];
        }

        $valid = [];
        foreach ($files as $file) {
            if (is_array($file) && ! empty($file['url'])) {
                $valid[] = ['url' => (string) $file['url'], 'name' => (string) ($file['name'] ?? '')];
            }
        }

        return $valid;
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function resolveProductType(array $configuration): ProductsTypes
    {
        $productTypeId = $configuration['product_type_id'] ?? null;
        if ($productTypeId === null || $productTypeId === '' || $productTypeId === 0) {
            // Product types own the attribute schema for products imported under
            // them. Without one, attributes have no type to attach to and the
            // imported products would be data-orphans. Fail fast — before any
            // CSV processing — with a message that points at the fix.
            throw new ValidationException(
                'Product imports require configuration.product_type_id on the FilesystemMapper. '
                . 'Without it, imported products cannot be associated with their product type, '
                . 'breaking attribute associations. Set product_type_id on the mapper before importing.'
            );
        }

        if ($this->filesystemImports->filesystem_mapper_id === null && isset($this->filesystemImports->extra['inline_product_import'])) {
            return new ResolveProductTypeAction($this->filesystemImports->app, $this->filesystemImports->company, $this->filesystemImports->user)
                ->execute(id: (int) $productTypeId);
        }

        return ProductsTypesRepository::getByIdOrGlobal((int) $productTypeId, $this->filesystemImports->company, $this->filesystemImports->app);
    }

    private function validateInlineVariant(array &$variant, array $configuration): void
    {
        foreach (['handler', 'product_name', 'name', 'sku'] as $field) {
            if (! is_scalar($variant[$field] ?? null) || trim((string) $variant[$field]) === '') {
                throw new ValidationException('Product import row requires ' . $field . '.');
            }
        }

        foreach ($variant['warehouses'] ?? [] as $warehouse) {
            Warehouses::getByIdFromCompanyApp((int) $warehouse['id'], $this->filesystemImports->company, $this->filesystemImports->app);
        }
        foreach ($variant['channels'] ?? [] as $channel) {
            Channels::getByIdFromCompanyApp((int) $channel['channels_id'], $this->filesystemImports->company, $this->filesystemImports->app);
            if (isset($channel['warehouses_id'])) {
                Warehouses::getByIdFromCompanyApp((int) $channel['warehouses_id'], $this->filesystemImports->company, $this->filesystemImports->app);
            }
        }
        if (isset($configuration['warehouse_id'])) {
            Warehouses::getByIdFromCompanyApp((int) $configuration['warehouse_id'], $this->filesystemImports->company, $this->filesystemImports->app);
            $stock = array_filter(
                [
                    'quantity' => $variant['quantity'] ?? null,
                    'price' => isset($variant['price']) ? $this->cleanPrice($variant['price']) : null,
                ],
                fn ($value) => $value !== null
            );
            $variant['warehouses'] = [[
                ...$stock,
                ...($variant['warehouses'][0] ?? []),
                'id' => (int) $configuration['warehouse_id'],
            ]];
        }
    }

    private function dropBlankValues(array $values): array
    {
        $filled = array_filter($values, fn (mixed $value): bool => ! blank($value));

        foreach (['warehouses', 'channels'] as $nested) {
            if (isset($filled[$nested])) {
                $filled[$nested] = array_map($this->dropBlankValues(...), $filled[$nested]);
            }
        }

        return $filled;
    }

    private function cleanPrice(mixed $price): float
    {
        if (is_numeric($price)) {
            return (float) $price;
        }

        if (is_string($price)) {
            return (float) preg_replace('/[\$,\s]/', '', $price);
        }

        return 0.0;
    }

    private function uploadJsonl(string $localPath): Filesystem
    {
        $service = $this->filesystemService ?? new FilesystemServices(
            $this->filesystemImports->app,
            $this->filesystemImports->company,
        );

        $uploadedFile = new UploadedFile(
            $localPath,
            'transformed-' . $this->filesystemImports->uuid . '.jsonl',
            'application/x-ndjson',
            null,
            true,
        );

        return $service->upload($uploadedFile, $this->filesystemImports->user);
    }

    public function mapper(array $template, array $data): array
    {
        $result = [];

        foreach ($template as $key => $value) {
            $targetKey = self::VARIANT_KEY_ALIASES[$key] ?? $key;

            if ($key === 'attributes' && is_array($value)) {
                $result[$targetKey] = $this->mapAttributes($value, $data);

                continue;
            }

            if (is_array($value) && ! FilesystemRowMapper::isExpression($value)) {
                $result[$targetKey] = $this->mapper($value, $data);

                continue;
            }

            $result[$targetKey] = FilesystemRowMapper::resolve($value, $data);

            if ($targetKey === 'categories') {
                $result[$targetKey] = is_array($result[$targetKey])
                    ? $result[$targetKey]
                    : $this->mapCategories((string) $result[$targetKey]);
            } elseif ($targetKey === 'tags' || $targetKey === 'product_tags') {
                $result[$targetKey] = Tag::normalizeNames($result[$targetKey]);
            } elseif (($targetKey === 'files' || $targetKey === 'product_files') && is_string($result[$targetKey]) && $result[$targetKey] !== '') {
                $result[$targetKey] = Date::explodeFileStringBasedOnDelimiter($result[$targetKey]);
            } elseif (is_string($result[$targetKey]) && Date::isValidDate($result[$targetKey])) {
                $result[$targetKey] = Date::createFromFormat($result[$targetKey]);
            }
        }

        return $result;
    }

    private function getFilePath(Filesystem $filesystem): string
    {
        $service = $this->filesystemService ?? new FilesystemServices($this->filesystemImports->app);

        return $service->getFileLocalPath($filesystem);
    }

    private function mapAttributes(array $attributeTemplate, array $data): array
    {
        $mappedAttributes = $this->mapper($attributeTemplate, $data);
        $result = [];

        foreach ($mappedAttributes as $attributeData) {
            if (! is_array($attributeData)) {
                continue;
            }

            $fromProduct = $attributeData['fromProduct'] ?? false;

            foreach ($attributeData as $key => $value) {
                if ($key !== 'fromProduct') {
                    $result[] = [
                        'fromProduct' => $fromProduct,
                        'name' => $key,
                        'value' => $value,
                    ];
                }
            }
        }

        return $result;
    }

    private function mapCategories(string $categoriesString): array
    {
        $categories = array_map('trim', explode(',', $categoriesString));

        return array_map(function ($categoryName) {
            return [
                'name' => $categoryName,
                'slug' => Str::slug($categoryName),
            ];
        }, array_values(array_filter($categories, fn (string $name) => $name !== '')));
    }
}
