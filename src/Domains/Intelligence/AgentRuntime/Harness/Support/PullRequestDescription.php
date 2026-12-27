<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Support;

use Baka\Support\Str;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;

/**
 * The agent's own handoff as a pull request a person can read. It already says what was done, what was decided
 * and why, which is better than anything generated a second time from the diff.
 */
final class PullRequestDescription
{
    private const int OUTPUT_LIMIT = 2000;

    public static function for(AgentTaskSession $session): string
    {
        $handoff = $session->handoffData();

        $sections = $handoff === null
            ? [self::section('Summary', self::plain((string) $session->handoff))]
            : [
                self::section('Summary', self::why($handoff) . self::bullets($handoff['done'] ?? null)),
                self::section('Testing', self::plain((string) $session->testsReport()) . self::output($handoff)),
                self::section('Notes', self::bullets([
                    ...self::decisions($handoff['decisions'] ?? null),
                    ...(array) ($handoff['gotchas'] ?? []),
                ])),
                self::section('Still to do', self::bullets($handoff['remaining'] ?? null)),
            ];

        $sections[] = self::section('Review', self::review($session, $handoff ?? []));
        $sections[] = "---\n_Opened by Kanvas for coding job #" . $session->task_id
            . '. Written by an agent: review before merging._';

        return implode("\n\n", array_filter($sections));
    }

    /**
     * @param array<string, mixed> $handoff
     */
    private static function review(AgentTaskSession $session, array $handoff): string
    {
        $report = CodingReview::of($session)->report();

        // What the handoff says of a review counts only when one ran.
        return $report !== null
            ? self::plain($report) . "\n\n" . self::bullets($handoff['review'] ?? null)
            : '';
    }

    /**
     * @param array<string, mixed> $handoff
     */
    private static function why(array $handoff): string
    {
        $why = is_string($handoff['why'] ?? null) ? Str::trimToNull(Str::squish($handoff['why'])) : null;

        return $why !== null ? self::plain($why) . "\n\n" : '';
    }

    /**
     * @param array<string, mixed> $handoff
     */
    private static function output(array $handoff): string
    {
        $tests = $handoff['tests'] ?? null;
        $output = is_array($tests) && is_string($tests['output'] ?? null) ? Str::trimToNull($tests['output']) : null;

        // Longer than any fence a command prints, so the output cannot close its own block.
        return $output !== null ? "\n\n``````\n" . Str::limit($output, self::OUTPUT_LIMIT) . "\n``````" : '';
    }

    private static function bullets(mixed $entries): string
    {
        $lines = [];

        foreach ((array) $entries as $entry) {
            $line = is_string($entry) ? Str::trimToNull(Str::squish($entry)) : null;

            if ($line !== null) {
                $lines[] = '- ' . self::plain($line);
            }
        }

        return implode("\n", $lines);
    }

    private static function section(string $title, string $body): ?string
    {
        $body = Str::trimToNull($body);

        return $body !== null ? '## ' . $title . "\n\n" . $body : null;
    }

    /**
     * @return list<string>
     */
    private static function decisions(mixed $decisions): array
    {
        $lines = [];

        foreach (is_array($decisions) ? $decisions : [] as $decision) {
            $parts = is_array($decision) ? [$decision['what'] ?? null, $decision['why'] ?? null] : [$decision];
            $lines[] = implode(' ', array_filter($parts, is_string(...)));
        }

        return $lines;
    }

    /**
     * Outside inline code, GitHub acts on what it reads: `@name` notifies a stranger, `fixes #12` closes an
     * issue on merge, and `<Name>` disappears as a tag.
     */
    private static function plain(string $text): string
    {
        $parts = preg_split('/(`[^`\n]+`)/', $text, flags: PREG_SPLIT_DELIM_CAPTURE) ?: [];

        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $parts[$i] = str_replace('<', '&lt;', (string) preg_replace('/([@#])(?=\w)/', "$1\u{200B}", $part));
            }
        }

        return implode('', $parts);
    }
}
