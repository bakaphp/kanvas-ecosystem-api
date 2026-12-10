<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Enums;

use Baka\Support\Str;

/**
 * The Kanvas an app talks to when the factory runs it. The factory's `.kanvas/device --env` loads that
 * environment's values into Metro itself, so the agent never reads an env file and a stray `.env.local`
 * cannot decide for it. `local` is the app's dev values with the checkout's `.env.local` on top.
 */
enum FactoryEnvironmentEnum: string
{
    case DEV = 'dev';
    case PROD = 'prod';
    case LOCAL = 'local';

    /** What every stage tool's `environment` argument says, so the four tools cannot drift apart. */
    public const string TOOL_ARGUMENT = 'The Kanvas the app runs against: dev or prod as the person last named it in '
        . 'this chat, which holds until they name another (leave it out to use that). local only when they said '
        . 'local. Never chosen by you: when they never named one, ask "dev or prod?" first.';

    /** A person says "development", "production" or "localhost" as often as the short names. */
    public static function fromAsked(?string $asked): ?self
    {
        return match (Str::lower(Str::trimToNull($asked) ?? '')) {
            'dev', 'development', 'develop' => self::DEV,
            'prod', 'production' => self::PROD,
            'local', 'localhost' => self::LOCAL,
            default => null,
        };
    }

    /**
     * Whether a person's own words name local Kanvas. A file name (`.env.local`) is not asking for it, and
     * "never local" still counts: the guard only stops a model choosing local on nobody's word.
     */
    public static function saysLocal(string $words): bool
    {
        return preg_match('/(?<![.\w])local(host)?\b/i', $words) === 1;
    }

    /**
     * The last of dev or prod named in a person's words. Local is left out: it never carries over, so
     * a complaint about local ("you ran it on local again") cannot make it the chat's environment.
     */
    public static function lastDevOrProdIn(string $words): ?self
    {
        if (preg_match_all('/(?<![.\w-])(dev|development|prod|production)\b/i', $words, $found) === 0) {
            return null;
        }

        return self::fromAsked(end($found[1]));
    }

    /** What a stage's `Environment:` line ({@see taskLine()}) says, read back off the task's text. */
    public static function inTaskText(string $text): ?self
    {
        return preg_match('/^Environment: (dev|prod|local)\b/m', $text, $line) === 1 ? self::from($line[1]) : null;
    }

    /** Production is real people's data: a run there looks, and writes only what the person asked for. */
    public function taskLine(): string
    {
        return 'Environment: ' . $this->value . match ($this) {
            self::PROD => ' (production Kanvas: real data. Look and read only; create, change or delete nothing '
                . 'unless the person asked for exactly that.)',
            default => '',
        };
    }

    public function deviceCommand(): string
    {
        return '`.kanvas/device app --env ' . $this->value . '`';
    }
}
