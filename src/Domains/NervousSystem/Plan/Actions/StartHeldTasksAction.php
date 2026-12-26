<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Plan\Actions;

use Illuminate\Support\Facades\Cache;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForTaskJob;

/**
 * Starts the tasks `WakeAgentForTaskJob` held behind this one, whoever finished it: an agent, a person or a
 * worker. Not on blocked: a blocked step keeps the ones behind it waiting for the orchestrator to decide.
 */
class StartHeldTasksAction
{
    public function __construct(
        private readonly Task $finished,
    ) {
    }

    public function execute(): void
    {
        $open = [PlanStatusEnum::DRAFT->value, PlanStatusEnum::ACTIVE->value];

        if (! in_array($this->finished->plan?->status, $open, true)) {
            return;
        }

        foreach ($this->finished->heldTasksThatMayStart() as $task) {
            // Factory work may start unmarked, so two steps ending together are told apart by the cache.
            $mine = $task->queued_at !== null
                ? $task->claimQueued()
                : Cache::add('task-start-' . $task->getId(), true, 60);

            if (! $mine) {
                continue;
            }

            WakeAgentForTaskJob::dispatch($task)->afterCommit();
        }
    }
}
