<?php

declare(strict_types=1);

namespace Kanvas\Analytics\DataTransferObject;

use BackedEnum;
use Closure;
use Kanvas\Analytics\Support\Sql;

/**
 * A row counted when `column` is set, or equals `equals` when one is given, and every `whereNull`
 * column is empty. The same definition reads as SQL for a COUNT and as PHP for one row in memory, so a
 * stored total and a live count cannot disagree on what they count.
 */
final readonly class AnalyticsCount
{
    /**
     * @param list<string> $whereNull
     */
    public function __construct(
        public string $column,
        public ?string $equals = null,
        public array $whereNull = []
    ) {
    }

    /**
     * @return array{sql: string, bindings: list<string>}
     */
    public function condition(string $table): array
    {
        $column = static fn (string $name): string => Sql::identifier($table . '.' . $name);

        $conditions = [$column($this->column) . ($this->equals === null ? ' IS NOT NULL' : ' = ?')];

        foreach ($this->whereNull as $empty) {
            $conditions[] = $column($empty) . ' IS NULL';
        }

        return [
            'sql' => implode(' AND ', $conditions),
            'bindings' => $this->equals === null ? [] : [$this->equals],
        ];
    }

    /**
     * @param Closure(string): mixed $read the row's value for a column
     */
    public function matches(Closure $read): bool
    {
        $value = $read($this->column);
        $value = $value instanceof BackedEnum ? $value->value : $value;

        if ($this->equals === null ? $value === null : (string) $value !== $this->equals) {
            return false;
        }

        foreach ($this->whereNull as $empty) {
            if ($read($empty) !== null) {
                return false;
            }
        }

        return true;
    }
}
