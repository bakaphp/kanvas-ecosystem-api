<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryEnvironmentEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\TaskDirectives;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Plan\Actions\UpdateTaskStatusAction;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;

/**
 * The person asking again for a fix that is already on the board. A fix still at work is left alone; a
 * blocked one goes back to the builder on its own plan and branch, with what they said this time added to
 * its step and on the environment they named now. A second fix for the same ask runs the change again on
 * another branch and leaves the first one blocked on the board for good.
 */
class ContinueFactoryFixAction
{
    private bool $sentBack = false;

    private bool $atWork = false;

    public function __construct(
        private readonly Plan $plan,
        private readonly string $request,
        private readonly FactoryEnvironmentEnum $environment,
        private readonly Agent $orchestrator,
    ) {
    }

    public function sentBack(): bool
    {
        return $this->sentBack;
    }

    /** A step of it is still running or waiting to run, so it was left alone. */
    public function atWork(): bool
    {
        return $this->atWork;
    }

    public function execute(): void
    {
        $steps = $this->plan->tasks()->whereNull('parent_task_id')->orderBy('sequence')->get();
        $this->atWork = $steps->contains(fn (Task $step): bool => ! $this->isFinished($step));

        if ($this->atWork) {
            return;
        }

        foreach ($steps as $step) {
            if ($step->status !== TaskStatusEnum::BLOCKED->value) {
                continue;
            }

            // Before the reset: going back to pending starts the run, and the run reads this text.
            $text = (string) preg_replace_callback(
                '/^Environment: .*$/m',
                fn (): string => $this->environment->taskLine(),
                (string) $step->description
            );
            $step->description = rtrim($text) . "\n\nThe person asked again, in their words:\n"
                . TaskDirectives::neutralize($this->request);
            $step->saveQuietly();

            new UpdateTaskStatusAction(
                task: $step,
                newStatus: TaskStatusEnum::PENDING,
                worker: $this->orchestrator,
            )->execute();

            $this->sentBack = true;
        }
    }

    private function isFinished(Task $step): bool
    {
        return TaskStatusEnum::tryFrom((string) $step->status)?->isTerminal() === true && ! $step->hasALiveRun();
    }
}
