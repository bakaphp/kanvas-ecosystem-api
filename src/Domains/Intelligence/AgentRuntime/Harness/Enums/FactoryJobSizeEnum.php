<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Enums;

use Baka\Support\Str;

/**
 * A ticket's job size, as the planner writes it. It is what a ticket's cost estimate is calibrated on: the
 * tickets of the same size that already landed.
 */
enum FactoryJobSizeEnum: string
{
    case S = 'S';
    case M = 'M';
    case L = 'L';
    case XL = 'XL';
    case XXL = 'XXL';
    case XXXL = 'XXXL';

    public static function fromArgument(?string $value): ?self
    {
        return self::tryFrom(Str::upper((string) Str::trimToNull($value)));
    }

    /**
     * "S, M, L" in plan order. A word that is no size is returned apart, so the caller can name it.
     *
     * @return array{sizes: list<self>, unknown: list<string>}
     */
    public static function listFrom(?string $value): array
    {
        $sizes = [];
        $unknown = [];

        foreach (preg_split('/[\s,;]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $size = self::fromArgument($word);

            if ($size === null) {
                $unknown[] = $word;
            } else {
                $sizes[] = $size;
            }
        }

        return ['sizes' => $sizes, 'unknown' => $unknown];
    }

    public static function names(): string
    {
        return implode(', ', array_column(self::cases(), 'value'));
    }
}
