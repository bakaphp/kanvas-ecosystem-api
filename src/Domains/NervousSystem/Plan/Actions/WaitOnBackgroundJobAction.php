<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Plan\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Capability\Models\McpAsyncJob;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Task;

/**
 * Parks a task whose turn ended while a job it started (a video rendering, a call a person must approve)
 * still owes its result. "It has started" would otherwise be recorded as the finished work.
 * `ResumeAgentFromMcpAsyncJob` takes it back out.
 */
class WaitOnBackgroundJobAction
{
    public function __construct(
        private readonly Task $task,
        private readonly Session $session,
    ) {
    }

    public function execute(): bool
    {
        $job = McpAsyncJob::query()
            ->unanswered()
            ->where('agents_id', $this->session->agents_id)
            ->where('session_uuid', $this->session->uuid)
            ->latest('expires_at')
            ->first();

        return $job !== null
            && DB::connection('intelligence')->transaction(fn (): bool => $this->park($job));
    }

    private function park(McpAsyncJob $job): bool
    {
        // Locked, so a person closing the task at the same moment is not overwritten.
        Task::query()->whereKey($this->task->getKey())->lockForUpdate()->first();
        $task = $this->task->refresh();

        if ($task->isTerminal()) {
            return false;
        }

        // The attempt and the start time are only stamped on the way through in_progress.
        if ($task->status === TaskStatusEnum::PENDING->value) {
            $task = new UpdateTaskStatusAction(
                task: $task,
                newStatus: TaskStatusEnum::IN_PROGRESS,
                fromSync: true,
            )->execute();
        }

        new UpdateTaskStatusAction(
            task: $task,
            newStatus: TaskStatusEnum::WAITING,
            blockedReason: $job->waitReason(),
            fromSync: true,
            // Past the job's own deadline, so the heartbeat only steps in when the resume was lost.
            wakeAt: $job->expires_at?->addMinutes(10),
        )->execute();

        return true;
    }
}
