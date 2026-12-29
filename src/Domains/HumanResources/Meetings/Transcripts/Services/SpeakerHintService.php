<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Transcripts\Services;

class SpeakerHintService
{
    /**
     * The `source_key` of a speaker known by name: one row per person for the whole meeting, and the
     * same row in every later transcript version.
     */
    public const string SOURCE_KEY = 'named';

    private const int LABEL_CHARS = 64;

    /**
     * Gives each segment the name of whoever the client saw speaking during it. A segment takes the
     * name its time overlaps most; one that overlaps none takes the name its model speaker mostly
     * got, and stays as the model labelled it when there is none. Everything heard on the recorder's
     * own channel is the recorder, whatever the model made of the voices in it.
     *
     * @param list<array{text: string, speaker_label: ?string, source_key: string, start_ms: ?int, end_ms: ?int, channel: ?int}> $segments
     * @param list<array{name: string, start_ms: int, end_ms: int, is_owner: bool}> $hints
     * @param list<int> $ownerChannels
     *
     * @return list<array{text: string, speaker_label: ?string, source_key: string, start_ms: ?int, end_ms: ?int, channel: ?int, display_name?: string}>
     */
    public function name(array $segments, array $hints, array $ownerChannels = [], ?string $ownerName = null): array
    {
        $ownerName = array_find($hints, static fn (array $hint): bool => $hint['is_owner'])['name'] ?? $ownerName;
        $heard = [];
        $totals = [];

        foreach ($segments as $index => $segment) {
            $onOwnerChannel = in_array($segment['channel'], $ownerChannels, true);

            if ($ownerName !== null && $onOwnerChannel) {
                $heard[$index] = $ownerName;

                continue;
            }

            // With the recorder on a channel of their own, a voice on another channel is never the
            // recorder, and a voice on theirs is nobody else, whatever the captions overlap.
            $overlaps = $this->overlaps($segment, match (true) {
                $ownerChannels === [] || $segment['channel'] === null => $hints,
                $onOwnerChannel => [],
                default => array_values(array_filter($hints, static fn (array $hint): bool => ! $hint['is_owner'])),
            });

            if ($overlaps === []) {
                continue;
            }

            arsort($overlaps);
            $heard[$index] = (string) array_key_first($overlaps);

            foreach ($overlaps as $name => $milliseconds) {
                $group = $this->group($segment);
                $totals[$group][$name] = ($totals[$group][$name] ?? 0) + $milliseconds;
            }
        }

        foreach ($segments as $index => $segment) {
            $name = $heard[$index] ?? $this->mostHeard($totals[$this->group($segment)] ?? [], $segment);

            if ($name !== null) {
                $segments[$index] = [
                    ...$segment,
                    'source_key' => self::SOURCE_KEY,
                    'speaker_label' => mb_substr($name, 0, self::LABEL_CHARS),
                    'display_name' => $name,
                ];
            }
        }

        return $segments;
    }

    /**
     * @return array<string, int> milliseconds of the segment each name was speaking for
     */
    private function overlaps(array $segment, array $hints): array
    {
        if ($segment['start_ms'] === null || $segment['end_ms'] === null) {
            return [];
        }

        $overlaps = [];

        foreach ($hints as $hint) {
            $shared = min($segment['end_ms'], $hint['end_ms']) - max($segment['start_ms'], $hint['start_ms']);

            if ($shared > 0) {
                $overlaps[$hint['name']] = ($overlaps[$hint['name']] ?? 0) + $shared;
            }
        }

        return $overlaps;
    }

    private function group(array $segment): string
    {
        return $segment['source_key'] . "\0" . ($segment['speaker_label'] ?? '');
    }

    /**
     * @param array<string, int> $totals
     */
    private function mostHeard(array $totals, array $segment): ?string
    {
        if ($totals === [] || $segment['speaker_label'] === null) {
            return null;
        }

        arsort($totals);

        return (string) array_key_first($totals);
    }
}
