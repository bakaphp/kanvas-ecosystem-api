<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Plan\Actions;

use Baka\Support\Str;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Task;

/**
 * Parks a task on the work it handed out; that work's ending takes it back out (`RecordChildOutcomeAction`).
 */
class WaitOnDelegatedWorkAction
{
    /**
     * @param list<string> $titles what it waits for
     * @param array<string, mixed>|null $result
     */
    public function __construct(
        private readonly Task $task,
        private readonly array $titles,
        private readonly ?array $result = null,
        private readonly ?Agent $worker = null,
    ) {
    }

    public function execute(): Task
    {
        $task = $this->task;

        // The attempt and the start time are only stamped on the way through in_progress.
        if ($task->status === TaskStatusEnum::PENDING->value) {
            $task = new UpdateTaskStatusAction(
                task: $task,
                newStatus: TaskStatusEnum::IN_PROGRESS,
                fromSync: true,
                worker: $this->worker,
            )->execute();
        }

        $titles = implode(', ', array_map(
            static fn (string $title): string => '"' . Str::limit($title, 80) . '"',
            $this->titles,
        ));

        return new UpdateTaskStatusAction(
            task: $task,
            newStatus: TaskStatusEnum::WAITING,
            result: $this->result,
            blockedReason: Str::limit('Waiting on delegated work: ' . $titles, 500),
            fromSync: true,
            worker: $this->worker,
        )->execute();
    }
}
