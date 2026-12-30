<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Runner\Exceptions;

use RuntimeException;

/**
 * The agent answered and said no: the command could not start, a file was missing, the type is unknown.
 * A RuntimeException because that is what the SSH client's callers already catch.
 */
class RunnerCommandFailedException extends RuntimeException
{
}
