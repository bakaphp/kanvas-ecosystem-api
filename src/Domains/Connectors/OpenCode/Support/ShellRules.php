<?php

declare(strict_types=1);

namespace Kanvas\Connectors\OpenCode\Support;

use Baka\Support\Str;
use Illuminate\Support\Facades\Cache;
use Kanvas\Connectors\OpenCode\Services\SessionConfigBuilder;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;

/**
 * Reads a set of opencode shell permissions the way opencode does: the last matching pattern wins, and a
 * chained line is refused whole when any one of its commands is.
 */
final readonly class ShellRules
{
    private const int KEEP_DAYS = 14;

    /**
     * @param array<string, string> $rules pattern => allow | ask | deny
     */
    public function __construct(
        private array $rules,
    ) {
    }

    /**
     * The rules a run started with. They depend on its machine, its repository's recipe and its kind, any of
     * which may have changed since.
     */
    public static function givenTo(AgentTaskSession $session): self
    {
        $rules = Cache::get(self::key($session));

        return new self(is_array($rules) ? $rules : SessionConfigBuilder::DEFAULT_BASH_RULES);
    }

    public function rememberFor(AgentTaskSession $session): void
    {
        Cache::put(self::key($session), $this->rules, now()->addDays(self::KEEP_DAYS));
    }

    /**
     * @return list<string>
     */
    public function allowed(): array
    {
        return array_keys($this->rules, 'allow', true);
    }

    public function isOpen(): bool
    {
        return ($this->rules['*'] ?? null) === 'allow';
    }

    /**
     * @return list<string>
     */
    public function refused(): array
    {
        return array_keys($this->rules, 'deny', true);
    }

    public function allows(string $command): bool
    {
        $verdict = 'deny';

        foreach ($this->rules as $pattern => $rule) {
            $pattern = (string) $pattern;

            // `ls *` also covers a bare `ls`.
            $isBareCommand = str_ends_with($pattern, ' *') && $command === substr($pattern, 0, -2);

            if ($isBareCommand || Str::is($pattern, $command)) {
                $verdict = $rule;
            }
        }

        return $verdict === 'allow';
    }

    /**
     * A refused line taken apart. When no single command in it explains the refusal (a rule added for that
     * session, a substitution this does not read), the whole line is what was refused.
     *
     * @return array{refused: list<string>, allowed: list<string>}
     */
    public function takeApart(string $line): array
    {
        if (str_contains($line, '$(') || str_contains($line, '`')) {
            return ['refused' => [$line], 'allowed' => []];
        }

        $commands = preg_split(
            '/(?:"[^"]*"|\'[^\']*\'|\d?>&\d?|&>)(*SKIP)(*FAIL)|&&|\|\||[;|&\n]/',
            $line
        ) ?: [];
        $commands = array_values(array_filter(array_map(
            static fn (string $command): string => trim($command, " \t\r()"),
            $commands
        )));

        $allowed = array_values(array_filter($commands, $this->allows(...)));
        $refused = array_values(array_diff($commands, $allowed));

        return $refused === []
            ? ['refused' => [$line], 'allowed' => []]
            : ['refused' => $refused, 'allowed' => $allowed];
    }

    private static function key(AgentTaskSession $session): string
    {
        return 'harness:shell-rules:' . $session->uuid;
    }
}
