<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Support;

use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentCodingRepositorySecret;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;

/**
 * Takes the repository's secret values out of anything a run says before a person reads it. The agent
 * may well `cat .env` while setting a project up, and its notes, questions and replies are posted to the
 * board, the conversation and notifications.
 *
 * A value shorter than MIN_LENGTH is left alone: `APP_ENV=local` or `DB_PORT=3306` would otherwise
 * blank out ordinary words and numbers all over the report.
 */
final readonly class SessionSecretRedactor
{
    public const string MASK = '[secret]';

    private const int MIN_LENGTH = 8;

    /**
     * @param list<string> $values longest first, so a value containing another is masked whole
     */
    private function __construct(
        private array $values,
    ) {
    }

    public static function for(AgentTaskSession $session): self
    {
        $agent = $session->agent;

        if ($agent === null) {
            return new self([]);
        }

        return self::fromFiles(AgentCodingRepositorySecret::filesFor($agent, $session->repo_slug));
    }

    /**
     * @param array<string, string> $files
     */
    public static function fromFiles(array $files): self
    {
        $values = [];

        foreach ($files as $content) {
            foreach (preg_split('/\R/', $content) ?: [] as $line) {
                $line = trim($line);

                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }

                foreach (self::valuesOf($line) as $value) {
                    if (strlen($value) >= self::MIN_LENGTH) {
                        $values[] = $value;
                    }
                }
            }
        }

        $values = array_values(array_unique($values));
        usort($values, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return new self($values);
    }

    /**
     * `KEY=value` (dotenv, quotes not part of the value), `"key": "value"` (a JSON credential), or else the whole
     * line (a key file). A base64 line is checked first: its `=` padding reads like an empty dotenv value.
     *
     * @return list<string>
     */
    private static function valuesOf(string $line): array
    {
        if (preg_match('/^[A-Za-z0-9+\/]{16,}={1,2}$/', $line) === 1) {
            return [$line];
        }

        if (preg_match('/^(?:export\s+)?[A-Za-z_][A-Za-z0-9_.-]*\s*=\s*(.*)$/', $line, $match) === 1) {
            $value = trim($match[1]);
            // What the program loads: the quoted part, or the value without its trailing comment.
            $loaded = preg_match('/^(["\'])(.*?)\1/', $value, $quoted) === 1
                ? $quoted[2]
                : trim((string) preg_replace('/\s+#.*$/', '', $value));

            return [trim($value, " \t\"'"), $loaded];
        }

        if (preg_match_all('/"[^"]+"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $line, $matches) > 0) {
            // Both spellings: `cat` prints the escaped one, a value read and echoed by a program the decoded one.
            $decoded = array_map(
                fn (string $raw): string => (string) json_decode('"' . $raw . '"', flags: JSON_INVALID_UTF8_SUBSTITUTE),
                $matches[1]
            );

            return [...$matches[1], ...$decoded];
        }

        return [trim($line, " \t\"',")];
    }

    public function redact(string $text): string
    {
        return $this->values === [] ? $text : str_replace($this->values, self::MASK, $text);
    }
}
