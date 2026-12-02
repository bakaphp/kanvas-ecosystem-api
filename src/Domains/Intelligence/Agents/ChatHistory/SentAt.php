<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\ChatHistory;

use Baka\Support\DateHelper;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * When a turn was sent, written into the text a model reads: the provider message format has no date
 * field, so an undated "today" from last week reads as today. Never stored, and only on a turn a person
 * wrote: a model writes its next reply in the shape of its past ones. Always absolute, so the same
 * history reads the same on the next turn.
 */
final class SentAt
{
    /** Message metadata: the instant a turn was sent already carrying its stamp. */
    public const string METADATA = 'sent_at';

    private const string FORMAT = 'D Y-m-d H:i';
    private const string SEPARATOR = ' · ';
    private const string STAMP = '(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun) \d{4}-\d{2}-\d{2} \d{2}:\d{2}';

    public static function of(DateTimeInterface|string|null $sentAt, ?string $timezone): string
    {
        if ($sentAt === null || $sentAt === '') {
            return '';
        }

        $moment = $sentAt instanceof DateTimeInterface
            ? Carbon::instance($sentAt)
            : Carbon::parse($sentAt, config('app.timezone'));

        return $moment
            ->setTimezone(DateHelper::validTimezone($timezone) ?? 'UTC')
            ->format(self::FORMAT);
    }

    public static function append(string $label, string $sentAt): string
    {
        return $sentAt === '' ? $label : $label . self::SEPARATOR . $sentAt;
    }

    public static function prefix(string $text, string $sentAt): string
    {
        return $sentAt === '' ? $text : "[{$sentAt}] {$text}";
    }

    public static function unprefix(string $text): string
    {
        return preg_replace('/^\[' . self::STAMP . '\] /u', '', $text) ?? $text;
    }

    public static function withoutStamps(string $text): string
    {
        $stamped = '/' . preg_quote(self::SEPARATOR, '/') . self::STAMP . '|\[' . self::STAMP . '\] /u';

        return preg_replace($stamped, '', $text) ?? $text;
    }
}
