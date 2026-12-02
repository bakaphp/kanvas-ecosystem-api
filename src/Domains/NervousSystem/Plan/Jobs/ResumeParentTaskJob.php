<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Plan\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Ledger\Enums\EventStatusEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Plan\Models\TaskChildOutcome;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Throwable;

/**
 * Hands a finished child's outcome to whoever was working the parent task.
 *
 * A worker that ran it has its own session keyed on the task and is resumed there, with the outcome as
 * its next instruction; a task the plan's own agent was driving is resumed through the plan wake, so the
 * fact lands in the plan's thread. A plan with no agent of its own is a PM's board work: the agent
 * holding the task (else the plan's creator) is woken on the project. Nobody to wake is a ledger error,
 * never a silent drop.
 *
 * Delivery is claimed on the outcome row before anything runs — the after-commit dispatch and the
 * reconciler can both queue this for the same row, and the parent must hear the result once.
 */
class ResumeParentTaskJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public const string REASON = 'child_outcome';

    public function __construct(
        public readonly TaskChildOutcome $outcome,
    ) {
        $this->onQueue('agent-task-worker');
    }

    public function handle(): void
    {
        /** @var Task|null $parent */
        $parent = $this->outcome->parent;

        if ($parent === null || $parent->plan === null) {
            return;
        }

        $this->overwriteAppService($parent->plan->app);

        if (! $this->outcome->claimDelivery()) {
            return;
        }

        try {
            $this->resume($parent);
        } catch (Throwable $e) {
            // Released so the reconciler tries again; a claimed-but-undelivered outcome would be the
            // one result the parent never hears.
            $this->outcome->releaseDelivery();

            throw $e;
        }
    }

    private function resume(Task $parent): void
    {
        $fact = $this->fact($parent);

        if ($parent->isTerminal()) {
            $parent->emitLedgerEvent('plan.task.child_outcome_after_close', payload: [
                'child_task_id' => $this->outcome->child_task_id,
                'outcome_id' => $this->outcome->getId(),
                'fact' => $fact,
            ]);

            return;
        }

        $plan = $parent->plan;
        $holder = $parent->agent ?? $plan->agent ?? $plan->createdByAgent;

        if ($holder === null) {
            $parent->emitLedgerEvent(
                'plan.task.child_outcome_undeliverable',
                status: EventStatusEnum::ERROR,
                payload: [
                    'child_task_id' => $this->outcome->child_task_id,
                    'outcome_id' => $this->outcome->getId(),
                    'reason' => 'Neither the task nor its plan has an agent to hand the result to.',
                ],
            );

            return;
        }

        if ($parent->agent_id === null) {
            $parent->agent_id = $holder->getId();
            $parent->saveQuietly();
        }

        $via = match (true) {
            $this->hasWorkerSession($parent) => 'worker',
            $plan->agent !== null => 'plan',
            $plan->project !== null => 'project',
            default => 'worker',
        };

        $parent->emitLedgerEvent('plan.task.child_outcome_delivered', payload: [
            'child_task_id' => $this->outcome->child_task_id,
            'outcome_id' => $this->outcome->getId(),
            'child_status' => $this->outcome->status,
            'resumed_via' => $via,
            'agent_id' => $holder->getId(),
        ]);

        match ($via) {
            'worker' => RunTaskWorkerJob::dispatch($parent, $fact),
            'plan' => WakeAgentForPlanJob::dispatch($plan, WakeAgentForPlanJob::REASON_CHILD_OUTCOME, $fact),
            // A task the PM holds on a plan nobody else owns: the PM was working it in its own turn, so
            // the answer comes back as a PM wake, which also answers in the conversation it was asked in.
            'project' => WakeAgentForProjectJob::dispatch(
                $plan->project,
                WakeAgentForProjectJob::REASON_CHILD_OUTCOME,
                $fact,
                wakeAgent: $holder,
                aboutPlan: $plan,
            ),
        };
    }

    private function hasWorkerSession(Task $parent): bool
    {
        return Session::query()
            ->where('apps_id', $parent->apps_id)
            ->where('entity_namespace', Task::class)
            ->where('entity_id', $parent->getId())
            ->exists();
    }

    /**
     * What the parent needs to decide its next move: which child, how it ended, what it produced,
     * and whether the objective it was started under is still the current one.
     */
    private function fact(Task $parent): string
    {
        /** @var Task|null $child */
        $child = $this->outcome->child;
        $title = $child?->title ?? 'a delegated task';
        $result = is_array($child?->result) ? $child->result : [];

        $lines = [sprintf(
            'Task #%d ("%s"), which you delegated from task #%d, is now %s.',
            $this->outcome->child_task_id,
            $title,
            $parent->getId(),
            $this->outcome->status,
        )];

        if ($this->outcome->summary !== null) {
            $lines[] = ($this->outcome->status === TaskStatusEnum::DONE->value ? 'Result: ' : 'Reason: ')
                . $this->outcome->summary;
        }

        foreach (['branch' => 'Branch', 'pull_request' => 'Pull request', 'outcome' => 'Push outcome'] as $key => $label) {
            if (is_string($result[$key] ?? null) && $result[$key] !== '') {
                $lines[] = $label . ': ' . $result[$key];
            }
        }

        if ($this->outcome->revision !== null && $this->outcome->revision < (int) $parent->revision) {
            $lines[] = sprintf(
                'It was started under revision %d of your task; the task has since changed to revision %d, '
                . 'so re-check it against the current objective before relying on it.',
                $this->outcome->revision,
                (int) $parent->revision,
            );
        }

        return implode("\n", $lines);
    }
}
