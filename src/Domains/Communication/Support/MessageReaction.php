<?php

declare(strict_types=1);

namespace Kanvas\Communication\Support;

/**
 * A phone sends a reaction to one of our texts as a text of its own, quoting ours: `Liked "…"`,
 * `👍 to "…"`. It says nothing new and expects no answer, but read as a message it is our own words
 * coming back with a thumbs-up, and an agent took one for a person approving a draft.
 *
 * Told apart by the quote, not by the word in front of it: that word changes with the phone and its
 * language, and the quote is always something we sent.
 */
final class MessageReaction
{
    /** "Removed an exclamation from" is the longest a phone writes in English. */
    private const int MAX_PREFIX_LENGTH = 40;

    /** A phone cuts a long quote short; a few words are not enough to say it is ours. */
    private const int MIN_CUT_QUOTE_LENGTH = 20;

    /**
     * @param iterable<string> $ourMessages what our side sent on the conversation
     */
    public static function isReactionTo(string $inbound, iterable $ourMessages): bool
    {
        $pattern = '/^[^"]{1,' . self::MAX_PREFIX_LENGTH . '}"(?<quoted>.+)"$/su';

        if (preg_match($pattern, self::normalize($inbound), $matches) !== 1) {
            return false;
        }

        $quoted = self::withoutEnding($matches['quoted']);

        if ($quoted === '') {
            return false;
        }

        foreach ($ourMessages as $ours) {
            $ours = self::withoutEnding(self::normalize($ours));

            if ($ours === $quoted
                || (mb_strlen($quoted) >= self::MIN_CUT_QUOTE_LENGTH && str_starts_with($ours, $quoted))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Phones curl the quotes, pad them, and slip a zero-width space after the emoji.
     */
    private static function normalize(string $text): string
    {
        $text = (string) preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $text);
        $text = strtr($text, [
            '“' => '"',
            '”' => '"',
            '„' => '"',
            '«' => '"',
            '»' => '"',
            '‘' => "'",
            '’' => "'",
        ]);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function withoutEnding(string $text): string
    {
        return trim((string) preg_replace('/[\s.…]+$/u', '', $text));
    }
}
