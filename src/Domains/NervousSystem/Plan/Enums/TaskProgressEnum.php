<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Plan\Enums;

enum TaskProgressEnum: string
{
    case STARTED = 'started';
    case LAUNCHED = 'launched';
    case WAITING_FOR_FACTORY = 'waiting_for_factory';
    case LAUNCH_FAILED = 'launch_failed';
    case FINISHED = 'finished';
    case BLOCKED = 'blocked';

    public function icon(): string
    {
        return match ($this) {
            self::STARTED => '▶️',
            self::LAUNCHED => '🚀',
            self::WAITING_FOR_FACTORY => '⏳',
            self::LAUNCH_FAILED, self::BLOCKED => '⚠️',
            self::FINISHED => '✅',
        };
    }

    /**
     * A launch re-checks its turn on the Mac every minute and two assigns can start one task twice, so each
     * kind is said once per occurrence. Waiting is the exception: it is said again every quarter hour, so a
     * run stuck behind another one never goes quiet.
     */
    public function onceEverySeconds(): int
    {
        return match ($this) {
            self::STARTED, self::FINISHED, self::BLOCKED => 120,
            self::WAITING_FOR_FACTORY => 900,
            self::LAUNCHED, self::LAUNCH_FAILED => 86400,
        };
    }
}
