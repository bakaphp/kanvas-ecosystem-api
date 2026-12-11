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
 * The person asking again for a stage that is already on the board (a fix, an upload). A stage still at
 * work is left alone; a blocked one goes back to the builder on its own plan, with what they said this
 * time added to its step and, when one is given, on the environment they named now. Answering it with the
 * plan alone left the blocker standing however often they asked, so a fix was opened again to get the
 * work done, and an upload never ran again at all.
 */
class ContinueFactoryStageAction
{
    private bool $sentBack = false;

    private bool $atWork = false;

    public function __construct(
        private readonly Plan $plan,
        private readonly string $request,
        private readonly Agent $orchestrator,
        private readonly ?FactoryEnvironmentEnum $environment = null,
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
            $text = $this->environment === null ? (string) $step->description : (string) preg_replace_callback(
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
