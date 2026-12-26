<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Exceptions;

use RuntimeException;

/**
 * The job was ended, usually cancelled, while it was still being started. Not a failure: whoever ended it
 * has already recorded and announced the outcome.
 */
class SessionEndedException extends RuntimeException
{
}
