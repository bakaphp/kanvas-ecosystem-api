<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Sentry\Enums;

enum IssueLevelEnum: string
{
    case DEBUG = 'debug';
    case INFO = 'info';
    case WARNING = 'warning';
    case ERROR = 'error';
    case FATAL = 'fatal';

    public const self DEFAULT_MINIMUM = self::ERROR;

    /**
     * An issue with no level, or one Sentry adds later, counts as an error: Sentry's own default, and
     * the safer side of the filter.
     */
    public static function fromIssue(mixed $level): self
    {
        $value = is_string($level) ? strtolower(trim($level)) : '';

        return self::tryFrom($value) ?? self::ERROR;
    }

    public function isAtLeast(self $minimum): bool
    {
        return $this->rank() >= $minimum->rank();
    }

    private function rank(): int
    {
        return match ($this) {
            self::DEBUG => 0,
            self::INFO => 1,
            self::WARNING => 2,
            self::ERROR => 3,
            self::FATAL => 4,
        };
    }
}
