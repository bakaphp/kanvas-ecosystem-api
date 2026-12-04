<?php

declare(strict_types=1);

namespace Kanvas\Communication\Support;

use Baka\Support\Str;

/**
 * A phone sends a reaction to one of our texts as a text of its own, quoting ours: `Liked "…"`,
 * `👍 to "…"`. It says nothing new and expects no answer, but read as a message it is our own words
 * coming back with a thumbs-up, and an agent took one for a person approving a draft.
 *
 * Both halves have to hold: what stands in front of the quote is a phone's wording for a reaction,
 * whole, and the quote is something we sent. The quote alone is not enough: `What do you mean by
 * "…"` quotes us too. A wording this does not know is answered as a message, because answering a
 * reaction is a nuisance and ignoring a customer's question is not.
 */
final class MessageReaction
{
    /** "Removed an exclamation from" is the longest a phone writes in English. */
    private const int MAX_PREFIX_LENGTH = 40;

    /** A phone cuts a long quote short; a few words are not enough to say it is ours. */
    private const int MIN_CUT_QUOTE_LENGTH = 20;

    /** One or more emoji, each with its variation selector or skin tone. */
    private const string EMOJI = '(?:\p{Extended_Pictographic}[\x{FE0F}\x{1F3FB}-\x{1F3FF}]?\s*)+';

    /** An emoji with or without "to" (`👍 to`, `Reacted 😂 to`), or a tapback as iOS spells it out. */
    private const string MARKER = '/^(?:'
        . '(?:reacted\s+)?' . self::EMOJI . '(?:to|a)?'
        . '|liked|loved|disliked|laughed at|emphasized|questioned'
        . '|removed an? (?:like|heart|dislike|laugh|exclamation|question mark) from'
        . '|le gustó|le encantó|no le gustó|se ri[oó] de|enfatizó|cuestionó'
        . ')$/iu';

    /**
     * Gmail mails a reaction as a reply of its own: the emoji, then `<name> reacted via Gmail <link>`.
     * The wording follows the reader's language; the link's campaign tag does not, so the emoji and
     * the link are what is matched, whole, and a mail that says anything more is a message.
     */
    private const string GMAIL_REACTION = '/^' . self::EMOJI
        . '[^<>]{1,200}<?https:\/\/www\.google\.com\/gmail\/about\/\S*utm_campaign=emojireactionemail[^\s>]*>?$/u';

    public static function isEmailReaction(string $inbound): bool
    {
        return preg_match(self::GMAIL_REACTION, self::normalize($inbound)) === 1;
    }

    /**
     * @param iterable<string> $ourMessages what our side sent on the conversation
     */
    public static function isReactionTo(string $inbound, iterable $ourMessages): bool
    {
        $pattern = '/^(?<marker>[^"]{1,' . self::MAX_PREFIX_LENGTH . '})"(?<quoted>.+)"$/su';

        if (preg_match($pattern, self::normalize($inbound), $matches) !== 1
            || preg_match(self::MARKER, trim($matches['marker'])) !== 1
        ) {
            return false;
        }

        $quoted = Str::withoutTrailingEllipsis($matches['quoted']);

        if ($quoted === '') {
            return false;
        }

        foreach ($ourMessages as $ours) {
            $ours = Str::withoutTrailingEllipsis(self::normalize($ours));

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
        return Str::squish(Str::straightenQuotes(Str::stripZeroWidth($text)));
    }
}
