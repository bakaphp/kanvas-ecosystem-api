<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\ChatHistory;

/**
 * The `[Lead: <title>]` annotation a person-keyed history puts in front of a turn so the model can
 * tell that person's deals apart. It is history-only: a model that copies it into a reply is cleaned
 * here, on the way out and when the stored reply is read back.
 */
final class LeadLabel
{
    /**
     * A run of labels at the start of a line, behind any HTML tags a formatted reply opens with. A title
     * may hold a bracketed part of its own: labels stored before for() escaped them were written verbatim.
     */
    private const string AT_LINE_START = '/^((?:[ \t]*<[a-z][^>\r\n]*>)*[ \t]*)'
        . '(?:\[Lead: (?:[^\[\]\r\n]|\[[^\[\]\r\n]*\])*+\][ \t]*)++/mi';

    /**
     * @param string $which what tells this lead from the person's others when a turn has one in scope
     *                      ("this lead", "earlier lead #12, Lost"): two leads of a person often share a
     *                      title, and a title says nothing about which one the conversation is on now
     */
    public static function for(string $leadTitle, string $which = ''): string
    {
        // A bracket or line break in the title would end the label early and leave the rest of the
        // title behind when it is stripped.
        $title = trim(str_replace(['[', ']', "\r", "\n"], ['(', ')', ' ', ' '], $leadTitle));

        if ($title === '') {
            return '';
        }

        return $which === '' ? "[Lead: {$title}] " : "[Lead: {$title} · {$which}] ";
    }

    public static function strip(string $text): string
    {
        return preg_replace(self::AT_LINE_START, '$1', $text) ?? $text;
    }
}
