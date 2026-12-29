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
    private const string AGREES_TO_STOP = '/^\W*(yes|yeah|yep|yup)\W+(please\s+)?\K(stop|cancel)(?=(\W+please)?\W*$)'
        . '|\b(stop|cancel)(?=\s+(it|them|this|that|all|(the|her|his|their)\s+(follow[- ]?up\s+)?(plans?|follow[- ]?ups?|ai))(\W+please)?\W*$)/u';
    private const string SAYS_NO = '/\b(no|nop|nope|nah|not|don\'?t|dont|never|stop|cancel\w*|wait|hold|abort|deny|denied'
        . '|reject\w*|espera|detente|det[eé]n\w*|nunca|todav[ií]a)\b/u';
    private const string SAYS_YES = '/\b(y|yes|yea|yeah|yeh|yep|yup|ya|ok|okay|okey|k|sure|go|proceed|continue|confirm\w*|approv\w*'
        . '|accept\w*|agree\w*|allow\w*|correct|send|do it|please do|si|s[ií]|dale|claro|adelante|hazlo|env[ií]a\w*|listo'
        . '|perfecto|confirmo|apruebo)\b|👍|✅/u';

    /**
     * @param bool $stopsSomething the question was whether to stop or cancel something, so "yes, cancel it"
     *                             agrees; "ok, cancel the request" still refuses
     */
    public static function read(string $message, bool $stopsSomething = false): self
    {
        $said = str_replace('’', "'", mb_strtolower($message));
        $said = (string) preg_replace(self::NOT_A_NO, ' ', $said);

        if ($stopsSomething) {
            $said = (string) preg_replace(self::AGREES_TO_STOP, ' ', $said);
        }

        return match (true) {
            preg_match(self::SAYS_NO, $said) === 1 => self::NO,
            preg_match(self::SAYS_YES, $said) === 1 => self::YES,
            default => self::UNCLEAR,
        };
    }
}
