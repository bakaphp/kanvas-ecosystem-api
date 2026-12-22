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

                // `KEY=value` (dotenv) or a bare line (a key file); quotes around a dotenv value are not
                // part of it.
                $value = str_contains($line, '=') ? substr($line, strpos($line, '=') + 1) : $line;
                $value = trim($value, " \t\"'");

                if (strlen($value) >= self::MIN_LENGTH) {
                    $values[] = $value;
                }
            }
        }

        $values = array_values(array_unique($values));
        usort($values, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return new self($values);
    }

    public function redact(string $text): string
    {
        return $this->values === [] ? $text : str_replace($this->values, self::MASK, $text);
    }
}
