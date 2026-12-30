<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Runner\Exceptions;

use Kanvas\Exceptions\ValidationException;

/**
 * The action was aimed at a screen this conversation has not looked at recently enough. Nothing was done; looking
 * again is all it takes.
 */
class ScreenNotSeenException extends ValidationException
{
}
