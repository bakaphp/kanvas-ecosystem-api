<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Support;

use Baka\Support\AllowedClass;
use Kanvas\Communication\Messages\Actions\LinkDeliveryMessageAction;
use Kanvas\Communication\Messages\DataTransferObject\Content;
use Kanvas\Guild\Customers\Exceptions\NothingToSendException;
use Kanvas\Guild\Leads\Contracts\LeadEmailBlocks;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Channels\Events\ChannelMessageUpdatedEvent;
use Kanvas\Social\Messages\Models\Message;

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
     * The blocks as the email carries them; their items stay on the message.
     *
     * @param array<string, array{html: string, text: string, items: list<array{title: string, photo: string|null, photos: list<string>}>}> $blocks
     *
     * @return array<string, array{html: string, text: string}>
     */
    public static function contentOf(array $blocks): array
    {
        return array_map(
            fn (array $block): array => ['html' => $block['html'], 'text' => $block['text']],
            $blocks
        );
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

        if (self::isEmpty($text) && $content->attachments === []) {
            throw new NothingToSendException(
                'The message only had vehicle placeholders, and there was no vehicle to fill them with'
            );
        }

        $content = $content->withText($text);

        return $subject !== null ? $content->withSubject($subject) : $content;
    }

    /** @param array<string, mixed> $result */
    public static function linkDelivery(Message $message, string $content, array $result): void
    {
        $outcome = ($result['success'] ?? true) === false
            ? []
            : self::outcomeIn($content, $result['block_items'] ?? []);

        // After linking, saving this copy could undo a provider event.
        if ($outcome !== []) {
            $message->message = [...$message->getMessage(), self::MESSAGE_KEY => $outcome];
            $message->saveQuietly();
        }

        new LinkDeliveryMessageAction($message)->execute($result);

        if ($outcome !== []) {
            ChannelMessageUpdatedEvent::dispatchOnChannelsOf($message);
        }
    }

    public static function isAllThereIs(string $text): bool
    {
        return trim($text) !== '' && self::isEmpty(self::remove($text, []));
    }

    /**
     * Only the gap each placeholder leaves is closed: the rest of the text keeps its own spacing.
     *
     * @param list<string> $filled
     */
    public static function remove(string $text, array $filled): string
    {
        $unfilled = array_diff(self::provider()?->placeholders() ?? [], $filled);
        $any = implode('|', array_map(fn (string $placeholder): string => preg_quote($placeholder, '/'), $unfilled));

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

    /**
     * A message written as HTML still has the tags that were around the placeholder.
     */
    private static function isEmpty(string $text): bool
    {
        $visible = html_entity_decode(strip_tags($text, '<img>'), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return preg_match('/^\s*$/u', $visible) === 1;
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
