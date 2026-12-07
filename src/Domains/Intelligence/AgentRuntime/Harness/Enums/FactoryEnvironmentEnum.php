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
