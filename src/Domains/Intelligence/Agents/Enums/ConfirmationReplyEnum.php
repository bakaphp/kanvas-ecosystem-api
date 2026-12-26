<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Enums;

/**
 * What a person's message says to "shall I do it?". Read here and not by the model, which is the one asking to act.
 * A no wins over a yes in the same message, and anything that is neither is asked again.
 */
enum ConfirmationReplyEnum: string
{
    case YES = 'yes';
    case NO = 'no';
    case UNCLEAR = 'unclear';

    private const string NOT_A_NO = '/\b(no (problem|worries|issue|prob)|why not)\b/u';
    private const string SAYS_NO = '/\b(no|nop|nope|nah|not|don\'?t|dont|never|stop|cancel\w*|wait|hold|abort|deny|denied'
        . '|reject\w*|espera|detente|det[eé]n\w*|nunca|todav[ií]a)\b/u';
    private const string SAYS_YES = '/\b(y|yes|yea|yeah|yeh|yep|yup|ya|ok|okay|okey|k|sure|go|proceed|continue|confirm\w*|approv\w*'
        . '|accept\w*|agree\w*|allow\w*|correct|send|do it|please do|si|s[ií]|dale|claro|adelante|hazlo|env[ií]a\w*|listo'
        . '|perfecto|confirmo|apruebo)\b|👍|✅/u';

    public static function read(string $message): self
    {
        $said = str_replace('’', "'", mb_strtolower($message));
        $said = (string) preg_replace(self::NOT_A_NO, ' ', $said);

        return match (true) {
            preg_match(self::SAYS_NO, $said) === 1 => self::NO,
            preg_match(self::SAYS_YES, $said) === 1 => self::YES,
            default => self::UNCLEAR,
        };
    }
}
