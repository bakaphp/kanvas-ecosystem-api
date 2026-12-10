<?php

declare(strict_types=1);

namespace Kanvas\TableViews\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\TableViews\Enums\TableViewColumnFormatEnum;
use Kanvas\TableViews\Enums\TableViewVisibilityEnum;
use Kanvas\Users\Models\Users;
use Spatie\LaravelData\Data;

class TableView extends Data
{
    public const int MAX_ENTITY_LENGTH = 64;
    public const int MAX_NAME_LENGTH = 255;
    public const int MAX_CUSTOM_COLUMNS = 20;
    public const int MAX_PATH_SEGMENTS = 8;

    public function __construct(
        public readonly AppInterface $app,
        public readonly CompanyInterface $company,
        public readonly Users $user,
        public readonly string $entity,
        public readonly string $name,
        public readonly array $filters,
        public readonly TableViewVisibilityEnum $visibility,
        public readonly ?array $sort = null,
        public readonly ?array $columns = null,
        public readonly ?bool $isLocked = null,
    ) {
    }

    public static function fromMultiple(
        AppInterface $app,
        Users $user,
        CompanyInterface $company,
        array $data
    ): self {
        return new self(
            app: $app,
            company: $company,
            user: $user,
            entity: self::requiredString($data['entity'] ?? null, 'entity', self::MAX_ENTITY_LENGTH),
            name: self::requiredString($data['name'] ?? null, 'name', self::MAX_NAME_LENGTH),
            filters: self::jsonObject($data['filters'] ?? null, 'filters'),
            visibility: TableViewVisibilityEnum::from((string) $data['visibility']),
            sort: self::jsonObject($data['sort'] ?? null, 'sort', nullable: true),
            columns: self::columns($data['columns'] ?? null),
            isLocked: isset($data['is_locked']) ? (bool) $data['is_locked'] : null,
        );
    }

    private static function requiredString(mixed $value, string $field, int $maxLength): string
    {
        $value = is_string($value) ? Str::trimToNull($value) : null;

        if ($value === null) {
            throw new ValidationException("The {$field} of a table view is required.");
        }

        if (mb_strlen($value) > $maxLength) {
            throw new ValidationException("The {$field} of a table view is longer than {$maxLength} characters.");
        }

        return $value;
    }

    private static function jsonObject(mixed $value, string $field, bool $nullable = false): ?array
    {
        if ($value === null && $nullable) {
            return null;
        }

        if (! is_array($value)) {
            throw new ValidationException("The {$field} of a table view must be an object or a list.");
        }

        return $value;
    }

    private static function columns(mixed $columns): ?array
    {
        $columns = self::jsonObject($columns, 'columns', nullable: true);

        if ($columns === null || ! array_key_exists('custom', $columns)) {
            return $columns;
        }

        $custom = $columns['custom'];

        if (! is_array($custom) || ! array_is_list($custom)) {
            throw new ValidationException('columns.custom must be a list.');
        }

        if (count($custom) > self::MAX_CUSTOM_COLUMNS) {
            throw new ValidationException(
                'A table view can have at most ' . self::MAX_CUSTOM_COLUMNS . ' custom columns.'
            );
        }

        foreach ($custom as $column) {
            self::assertCustomColumn($column);
        }

        return $columns;
    }

    private static function assertCustomColumn(mixed $column): void
    {
        if (! is_array($column)) {
            throw new ValidationException('Each custom column must be an object with path, label and format.');
        }

        $path = $column['path'] ?? null;
        $pattern = '/^metadata(\.[A-Za-z0-9_-]+){1,' . (self::MAX_PATH_SEGMENTS - 1) . '}$/';

        if (! is_string($path) || preg_match($pattern, $path) !== 1) {
            throw new ValidationException(
                'A custom column path must start with "metadata." and have at most '
                . self::MAX_PATH_SEGMENTS . ' segments of letters, digits, "_" or "-".'
            );
        }

        if (! is_string($column['label'] ?? null) || Str::trimToNull($column['label']) === null) {
            throw new ValidationException("The custom column {$path} needs a label.");
        }

        $format = $column['format'] ?? null;

        if (! is_string($format) || TableViewColumnFormatEnum::tryFrom($format) === null) {
            throw new ValidationException("The custom column {$path} has an unknown format.");
        }
    }
}
