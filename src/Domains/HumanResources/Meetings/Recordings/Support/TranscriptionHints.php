<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Recordings\Support;

use Baka\Support\Str;

/**
 * What a client knows about a recording that the audio alone does not say: the languages spoken, the
 * names and terms worth spelling right, and who was speaking when (the captions of the call).
 */
final class TranscriptionHints
{
    /**
     * The transcribe model takes at most this many terms.
     */
    public const int MAX_VOCABULARY = 1000;

    public const int MAX_LANGUAGE_CODES = 8;

    public const int MAX_SPEAKER_HINTS = 20000;

    /**
     * @return array{language_codes?: list<string>, vocabulary?: list<string>, speaker_hints?: list<array{name: string, start_ms: int, end_ms: int, is_owner: bool}>}|null
     */
    public static function fromInput(array $input): ?array
    {
        $hints = array_filter([
            'language_codes' => self::strings($input['language_codes'] ?? [], self::MAX_LANGUAGE_CODES),
            'vocabulary' => self::strings($input['vocabulary'] ?? [], self::MAX_VOCABULARY),
            'speaker_hints' => self::speakerHints($input['speaker_hints'] ?? []),
        ]);

        return $hints === [] ? null : $hints;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $values, int $limit): array
    {
        $clean = array_filter(array_map(
            static fn (mixed $value): ?string => is_scalar($value) ? Str::trimToNull((string) $value) : null,
            is_array($values) ? $values : [],
        ));

        return array_slice(array_values(array_unique($clean)), 0, $limit);
    }

    /**
     * @return list<array{name: string, start_ms: int, end_ms: int, is_owner: bool}>
     */
    private static function speakerHints(mixed $values): array
    {
        $hints = [];

        foreach (is_array($values) ? $values : [] as $value) {
            $name = is_array($value) ? Str::trimToNull((string) ($value['name'] ?? '')) : null;
            $start = (int) ($value['start_ms'] ?? 0);
            $end = (int) ($value['end_ms'] ?? 0);

            if ($name !== null && $end > $start && $start >= 0) {
                $hints[] = [
                    'name' => $name,
                    'start_ms' => $start,
                    'end_ms' => $end,
                    'is_owner' => (bool) ($value['is_owner'] ?? false),
                ];
            }
        }

        return array_slice($hints, 0, self::MAX_SPEAKER_HINTS);
    }
}
