<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Mapping;

use Carbon\Carbon;
use Kanvas\Connectors\HubSpot\Enums\ObjectTypeEnum;

/**
 * A HubSpot activity as the text of a Kanvas note: its kind, its headline facts, then its body.
 */
final class ActivityRenderer
{
    /**
     * @return list<string>
     */
    public static function properties(ObjectTypeEnum $type): array
    {
        return [
            'hs_timestamp',
            'hubspot_owner_id',
            ...match ($type) {
                ObjectTypeEnum::NOTE => ['hs_note_body'],
                ObjectTypeEnum::CALL => [
                    'hs_call_title',
                    'hs_call_body',
                    'hs_call_direction',
                    'hs_call_status',
                    'hs_call_duration',
                ],
                ObjectTypeEnum::MEETING => [
                    'hs_meeting_title',
                    'hs_meeting_body',
                    'hs_meeting_start_time',
                    'hs_meeting_outcome',
                ],
                ObjectTypeEnum::EMAIL => ['hs_email_subject', 'hs_email_text', 'hs_email_direction'],
                ObjectTypeEnum::TASK => ['hs_task_subject', 'hs_task_body', 'hs_task_status'],
                default => [],
            },
        ];
    }

    /**
     * @param array<string, mixed> $properties
     */
    public static function render(ObjectTypeEnum $type, array $properties): string
    {
        $value = fn (string $name): string => trim(strip_tags((string) ($properties[$name] ?? '')));

        [$label, $facts, $body] = match ($type) {
            ObjectTypeEnum::NOTE => ['Note', [], $value('hs_note_body')],
            ObjectTypeEnum::CALL => ['Call', [
                $value('hs_call_title'),
                $value('hs_call_direction'),
                $value('hs_call_status'),
                self::duration($value('hs_call_duration')),
            ], $value('hs_call_body')],
            ObjectTypeEnum::MEETING => ['Meeting', [
                $value('hs_meeting_title'),
                self::date($value('hs_meeting_start_time')),
                $value('hs_meeting_outcome'),
            ], $value('hs_meeting_body')],
            ObjectTypeEnum::EMAIL => ['Email', [
                $value('hs_email_subject'),
                $value('hs_email_direction'),
            ], $value('hs_email_text')],
            ObjectTypeEnum::TASK => ['Task', [
                $value('hs_task_subject'),
                $value('hs_task_status'),
                self::date($value('hs_timestamp')),
            ], $value('hs_task_body')],
            default => ['Activity', [], ''],
        };

        $parts = ['HubSpot ' . strtolower($label), ...$facts];
        $headline = implode(' · ', array_filter($parts, fn (string $part): bool => $part !== ''));

        return $body === '' ? $headline : $headline . "\n\n" . $body;
    }

    /**
     * When the activity happened in HubSpot (`hs_timestamp`), which HubSpot sends as an ISO date or as
     * epoch milliseconds depending on the API.
     *
     * @param array<string, mixed> $properties
     */
    public static function occurredAt(array $properties): ?Carbon
    {
        $value = trim((string) ($properties['hs_timestamp'] ?? ''));

        if ($value === '') {
            return null;
        }

        return ctype_digit($value) ? Carbon::createFromTimestampMs((int) $value) : Carbon::parse($value);
    }

    private static function duration(string $milliseconds): string
    {
        if (! is_numeric($milliseconds) || (int) $milliseconds <= 0) {
            return '';
        }

        $seconds = intdiv((int) $milliseconds, 1000);

        return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    private static function date(string $value): string
    {
        return $value === '' ? '' : Carbon::parse($value)->utc()->format('Y-m-d H:i') . ' UTC';
    }
}
