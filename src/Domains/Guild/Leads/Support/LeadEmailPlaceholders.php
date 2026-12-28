<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Support;

use Baka\Support\AllowedClass;
use Kanvas\Communication\Messages\DataTransferObject\Content;
use Kanvas\Guild\Customers\Exceptions\NothingToSendException;
use Kanvas\Guild\Leads\Contracts\LeadEmailBlocks;
use Kanvas\Guild\Leads\Models\Lead;

final class LeadEmailPlaceholders
{
    public const string MESSAGE_KEY = 'email_blocks';

    /**
     * @return array<string, array{html: string, text: string, items: list<array{title: string, photo: string|null, photos: list<string>}>}>
     */
    public static function blocksFor(Lead $lead, string $text): array
    {
        return self::provider()?->blocksFor($lead, $text) ?? [];
    }

    /**
     * What each placeholder of the text became; one that was left out has no items.
     *
     * @param array<string, list<array{title: string, photo: string|null, photos: list<string>}>> $items
     *
     * @return list<array{placeholder: string, items: list<array{title: string, photo: string|null, photos: list<string>}>}>
     */
    public static function outcomeIn(string $text, array $items): array
    {
        return collect(self::provider()?->placeholders() ?? [])
            ->filter(fn (string $placeholder): bool => str_contains($text, $placeholder))
            ->map(fn (string $placeholder): array => [
                'placeholder' => $placeholder,
                'items' => $items[$placeholder] ?? [],
            ])
            ->values()
            ->all();
    }

    /**
     * @throws NothingToSendException
     */
    public static function withoutUnfilled(Content $content): Content
    {
        $subject = $content->subject !== null ? self::remove($content->subject, []) : null;
        $text = self::remove($content->text, array_keys($content->email->blocks ?? []));

        if ($text === $content->text && $subject === $content->subject) {
            return $content;
        }

        if ($text === '' && $content->attachments === []) {
            throw new NothingToSendException(
                'The message only had vehicle placeholders, and there was no vehicle to fill them with'
            );
        }

        $content = $content->withText($text);

        return $subject !== null ? $content->withSubject($subject) : $content;
    }

    public static function isAllThereIs(string $text): bool
    {
        return trim($text) !== '' && self::remove($text, []) === '';
    }

    /**
     * @param list<string> $filled
     */
    private static function remove(string $text, array $filled): string
    {
        $without = str_replace(array_diff(self::provider()?->placeholders() ?? [], $filled), '', $text);

        return $without === $text
            ? $text
            : trim((string) preg_replace(['/\n{3,}/', '/ {2,}/'], ["\n\n", ' '], $without));
    }

    /**
     * Null on a server whose cached config predates the key: every message goes through here.
     */
    private static function provider(): ?LeadEmailBlocks
    {
        $class = AllowedClass::resolve(config('communication.lead_email_blocks'), LeadEmailBlocks::class);

        return $class !== null ? new $class() : null;
    }
}
