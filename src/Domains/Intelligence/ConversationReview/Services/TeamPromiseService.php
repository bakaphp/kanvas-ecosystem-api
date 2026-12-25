<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\Services;

/**
 * Whether a reply tells the customer that a person on the team knows about the request, or will act on it.
 */
final class TeamPromiseService
{
    private const string TEAM = '(?:team|sales(?:person|\s+rep\w*|\s+manager|\s+department)?|manager|specialist|advisor|adviser|'
        . 'consultant|representative|service\s+department|body\s+shop|colleague)';

    private const string EQUIPO = '(?:equipo|vendedora?|asesora?|gerente|representante|especialista|departamento)';

    private const array PATTERNS = [
        // "I've passed your request to our sales team", "I let the manager know"
        '/\bI(?:\'ve|\s+have|\s+just|\s+also)*\s+(?:passed|shared|sent|forwarded|notified|told|let|alerted|asked|informed|relayed|flagged|'
            . 'submitted)\b[^.?!]{0,100}\b' . self::TEAM . '\b/iu',
        // "I'll have our team confirm", "I will check with the manager"
        '/\bI(?:\'ll|\s+will|\'m\s+going\s+to)\s+(?:have|ask|get|let|pass|notify|tell|check\s+with|share|forward)\b[^.?!]{0,100}\b'
            . self::TEAM . '\b/iu',
        // "our team will follow up with transport options"
        '/\b' . self::TEAM . '\b[^.?!]{0,60}?(?:\'ll|\bwill|\bis\s+going\s+to)\s+(?:(?!not\b|never\b|no\b)\w+\s+){0,2}?(?:follow|contact|call|reach|get\s+back|be\s+in\s+touch|'
            . 'confirm|send|text|email|check|finalize|reply)\b/iu',
        // "le pasé su solicitud a nuestro equipo", "ya informé al vendedor"
        '/\b(?:pas[eé]|he\s+pasado|envi[eé]|he\s+enviado|compart[ií]|he\s+compartido|inform[eé]|he\s+informado|avis[eé]|he\s+avisado|'
            . 'notifiqu[eé]|he\s+notificado)(?!\p{L})[^.?!]{0,100}\b' . self::EQUIPO . '\b/iu',
        // "nuestro equipo se pondrá en contacto"
        '/\b' . self::EQUIPO . '\b(?:(?!\bno\b)[^.?!]){0,60}\b(?:pondr[aá]|contactar[aá]|llamar[aá]|comunicar[aá]|confirmar[aá]|escribir[aá]|'
            . 'enviar[aá]|dar[aá]\s+seguimiento|va\s+a)(?!\p{L})/iu',
    ];

    /**
     * The words that make the promise, or null.
     */
    public static function find(string $reply): ?string
    {
        $reply = str_replace(['’', '‘'], "'", $reply);

        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $reply, $match) === 1) {
                return trim($match[0]);
            }
        }

        return null;
    }
}
