<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Support;

final class HandoffJson
{
    /**
     * The handoff is asked for as bare JSON, but models wrap it in prose or a fenced block often enough
     * that refusing those would throw away most of what we asked for.
     *
     * Candidates are tried in order of how likely they are to be the real payload. A fenced block wins,
     * then each balanced `{...}` span. A greedy "first brace to last brace" match looks like it would
     * work and does not: prose mentioning `{placeholder}` before the JSON swallows both into one
     * unparseable string, and the extraction silently yields nothing.
     *
     * @return array<string, mixed>|null
     */
    public static function decode(string $handoff): ?array
    {
        foreach (self::jsonCandidates($handoff) as $candidate) {
            $decoded = json_decode(trim($candidate), true);

            if (is_array($decoded)) {
                /** @var array<string, mixed> $decoded */
                return $decoded;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function jsonCandidates(string $handoff): array
    {
        $candidates = [$handoff];

        if (preg_match('/```(?:json)?\s*(\{.*?\})\s*```/s', $handoff, $fenced) === 1) {
            $candidates[] = $fenced[1];
        }

        return [...$candidates, ...self::balancedObjects($handoff)];
    }

    /**
     * Every balanced `{...}` span, longest first — the handoff object contains nested objects, so the
     * outermost balanced span is the one wanted. Quoted strings are skipped so a brace inside a value
     * cannot end the scan early.
     *
     * Counted in BYTES, because `$text[$i]` and `substr()` are byte operations. `mb_strlen` here made
     * the loop stop short of the end of any string holding a multi-byte character — so a handoff
     * written in Spanish lost its memories and reported none, rather than failing.
     *
     * @return list<string>
     */
    private static function balancedObjects(string $text): array
    {
        $spans = [];
        $length = strlen($text);

        for ($start = 0; $start < $length; $start++) {
            if ($text[$start] !== '{') {
                continue;
            }

            $depth = 0;
            $inString = false;
            $escaped = false;

            for ($i = $start; $i < $length; $i++) {
                $char = $text[$i];

                if ($escaped) {
                    $escaped = false;

                    continue;
                }

                if ($char === '\\') {
                    $escaped = true;

                    continue;
                }

                if ($char === '"') {
                    $inString = ! $inString;

                    continue;
                }

                if ($inString) {
                    continue;
                }

                if ($char === '{') {
                    $depth++;
                } elseif ($char === '}') {
                    $depth--;

                    if ($depth === 0) {
                        $spans[] = substr($text, $start, $i - $start + 1);

                        break;
                    }
                }
            }
        }

        usort($spans, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $spans;
    }
}
