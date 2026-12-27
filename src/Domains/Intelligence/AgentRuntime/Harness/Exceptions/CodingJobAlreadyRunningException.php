<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Exceptions;

use Kanvas\Exceptions\ValidationException;

/**
 * The work is already running as another job, so a second one was not started.
 */
class CodingJobAlreadyRunningException extends ValidationException
{
    public function __construct(
        public readonly int $jobId,
        string $repository,
    ) {
        parent::__construct('Job ' . $jobId . ' is already running on ' . $repository . '.');
    }
}
