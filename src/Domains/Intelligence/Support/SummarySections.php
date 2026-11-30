<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Support;

/**
 * The list sections of a conversation summary ("Action items:", "Key questions:", "Topics:"), in the
 * layout meeting notes and call messages share: a label line, then one "- " line per item. An empty
 * list leaves its section out.
 */
final class SummarySections
{
    /**
     * @param array<string, array<mixed>> $sections label => items, in the order to show them
     *
     * @return list<string> the rendered sections, empty ones left out
     */
    public static function render(array $sections): array
    {
        $rendered = [];

        foreach ($sections as $label => $items) {
            $section = self::section((string) $label, $items);
            if ($section !== null) {
                $rendered[] = $section;
            }
        }

        return $rendered;
    }

    /**
     * @param array<mixed> $items
     */
    public static function section(string $label, array $items): ?string
    {
        return $items !== [] ? "{$label}:\n- " . implode("\n- ", $items) : null;
    }
}
