<?php

declare(strict_types=1);

namespace Kanvas\Analytics\Support;

final class Sql
{
    /**
     * `table.column` → `` `table`.`column` ``, with any backtick inside a name dropped.
     */
    public static function identifier(string $name): string
    {
        return implode('.', array_map(
            static fn (string $part): string => '`' . str_replace('`', '', $part) . '`',
            explode('.', $name),
        ));
    }
}
