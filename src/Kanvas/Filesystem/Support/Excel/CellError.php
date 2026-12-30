<?php

declare(strict_types=1);

namespace Kanvas\Filesystem\Support\Excel;

/** Keeps an error cell apart from text that only looks like one. */
final readonly class CellError
{
    public function __construct(public string $code)
    {
    }
}
