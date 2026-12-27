<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Harness\Concerns;

use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\CodingJobAlreadyRunningException;

/**
 * Not a failure: told it failed, the agent blocks a task whose job is running.
 */
trait ReportsRunningJob
{
    /**
     * @return array<string, mixed>
     */
    private function alreadyRunning(CodingJobAlreadyRunningException $e): array
    {
        return $this->noop(
            ['job_id' => $e->jobId, 'message' => $e->getMessage()],
            guidance: 'No second job was started. If job ' . $e->jobId . ' is this same work, it reports back on its '
                . 'own: do not start it again and do not block the task. If yours is different work, nothing starts it '
                . 'later: report your task blocked by that job.'
        );
    }
}
