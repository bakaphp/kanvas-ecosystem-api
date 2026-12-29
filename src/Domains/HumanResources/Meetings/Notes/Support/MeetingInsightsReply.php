<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Notes\Support;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The Meeting Notes agent's reply, read into the shape the insights are stored in. Everything in it
 * is a model's word: wrong types are dropped, not trusted.
 */
final class MeetingInsightsReply
{
    private const array SENTIMENTS = ['positive', 'neutral', 'negative', 'mixed'];

    /**
     * @return array{headline: string, overview: string, key_points: list<string>, decisions: list<string>, key_questions: list<array{question: string, answer: ?string, at_ms: ?int}>, chapters: list<array{title: string, summary: string, start_ms: ?int, end_ms: ?int}>, action_items: list<array{text: string, owner: ?string, due_at: ?Carbon, at_ms: ?int}>, sentiment: ?string, score: ?int}|null null when the reply is not the JSON asked for
     */
    public static function parse(string $reply): ?array
    {
        $json = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($reply)));
        $data = json_decode($json, true);

        if (! is_array($data) || self::text($data['overview'] ?? null) === null) {
            return null;
        }

        $sentiment = strtolower(self::text($data['sentiment'] ?? null) ?? '');

        return [
            'headline' => mb_substr(self::text($data['headline'] ?? null) ?? '', 0, 512),
            'overview' => (string) self::text($data['overview']),
            'key_points' => self::strings($data['key_points'] ?? []),
            'decisions' => self::strings($data['decisions'] ?? []),
            'key_questions' => self::rows($data['key_questions'] ?? [], static fn (array $row): ?array => [
                'question' => self::text($row['question'] ?? null),
                'answer' => self::text($row['answer'] ?? null),
                'at_ms' => self::milliseconds($row['at_seconds'] ?? null),
            ], 'question'),
            'chapters' => self::rows($data['chapters'] ?? [], static fn (array $row): ?array => [
                'title' => self::text($row['title'] ?? null),
                'summary' => self::text($row['summary'] ?? null) ?? '',
                'start_ms' => self::milliseconds($row['start_seconds'] ?? null),
                'end_ms' => self::milliseconds($row['end_seconds'] ?? null),
            ], 'title'),
            'action_items' => self::rows($data['action_items'] ?? [], static fn (array $row): ?array => [
                'text' => self::text($row['text'] ?? null),
                'owner' => self::text($row['owner'] ?? null),
                'due_at' => self::date($row['due_at'] ?? null),
                'at_ms' => self::milliseconds($row['at_seconds'] ?? null),
            ], 'text'),
            'sentiment' => in_array($sentiment, self::SENTIMENTS, true) ? $sentiment : null,
            'score' => is_numeric($data['score'] ?? null) ? max(0, min(100, (int) $data['score'])) : null,
        ];
    }

    /**
     * A model's value as text; anything that is not a scalar (a list where a name was asked) is dropped.
     */
    private static function text(mixed $value): ?string
    {
        return is_scalar($value) ? Str::trimToNull((string) $value) : null;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $values): array
    {
        return array_values(array_filter(array_map(
            self::text(...),
            is_array($values) ? $values : [],
        )));
    }

    /**
     * @return list<array<string, mixed>> the rows that have their `$required` text
     */
    private static function rows(mixed $values, callable $read, string $required): array
    {
        $rows = [];

        foreach (is_array($values) ? $values : [] as $value) {
            $row = is_array($value) ? $read($value) : null;

            if ($row !== null && $row[$required] !== null) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    private static function milliseconds(mixed $seconds): ?int
    {
        return is_numeric($seconds) && $seconds >= 0 ? (int) round((float) $seconds * 1000) : null;
    }

    private static function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || Str::trimToNull($value) === null) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The same insights as the Markdown note a client that only reads `MeetingNote.body` shows.
     */
    public static function toMarkdown(array $insights): string
    {
        $sections = [
            ($insights['headline'] !== '' ? '# ' . $insights['headline'] . "\n\n" : '') . $insights['overview'],
            self::bullets('Key points', $insights['key_points']),
            self::bullets('Decisions', $insights['decisions']),
            self::bullets('Action items', array_map(
                static fn (array $item): string => ($item['owner'] !== null ? $item['owner'] . ': ' : '') . $item['text']
                    . ($item['due_at'] !== null ? ' (' . $item['due_at']->toDateString() . ')' : ''),
                $insights['action_items'],
            )),
            self::bullets('Key questions', array_map(
                static fn (array $row): string => $row['question'] . ($row['answer'] !== null ? ' — ' . $row['answer'] : ''),
                $insights['key_questions'],
            )),
        ];

        return implode("\n\n", array_filter($sections));
    }

    /**
     * @param list<string> $lines
     */
    private static function bullets(string $title, array $lines): string
    {
        return $lines === [] ? '' : '## ' . $title . "\n" . implode("\n", array_map(static fn (string $line): string => '- ' . $line, $lines));
    }
}
