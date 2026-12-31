<?php

declare(strict_types=1);

namespace Kanvas\Communication\Support;

final class PlaceholderGaps
{
    /**
     * Takes the placeholders out of the text and closes the gap each one leaves. Only the gap is changed:
     * the rest of the text keeps its own spacing.
     *
     * @param list<string> $placeholders
     */
    public static function close(string $text, array $placeholders): string
    {
        $any = implode('|', array_map(
            static fn (string $placeholder): string => preg_quote($placeholder, '/'),
            $placeholders
        ));

        if ($any === '' || preg_match("/{$any}/", $text) !== 1) {
            return $text;
        }

        return trim((string) preg_replace_callback(
            "/\\s*(?:(?:{$any})\\s*)+/",
            fn (array $gap): string => match (preg_match_all('/\R/', $gap[0])) {
                0 => ' ',
                1 => "\n",
                default => "\n\n",
            },
            $text
        ));
    }
}
