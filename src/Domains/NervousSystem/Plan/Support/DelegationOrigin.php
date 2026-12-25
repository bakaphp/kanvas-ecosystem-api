<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Plan\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\DispatchHarnessTaskAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;

/**
 * Where a delegation was made from, read off the session the dispatching turn ran in.
 *
 * A worker's session is keyed on its Task and a plan wake's on its Plan, so the session is the one
 * place that says whether a new coding job or sub-task has a parent — and which task waits for it.
 * A plan wake names no task, so the job is matched to one of the plan's (`forTask()`): with no parent task
 * its ending reaches nobody.
 * A user chat has neither; the outcome then goes back to the conversation the way it always has.
 */
final readonly class DelegationOrigin
{
    private function __construct(
        public ?Task $task,
        public ?Plan $plan,
    ) {
    }

    public static function none(): self
    {
        return new self(null, null);
    }

    public static function fromSession(?Session $session): self
    {
        if ($session === null || ! $session->entity_id || ! $session->entity_namespace) {
            return self::none();
        }

        if ($session->entity_namespace === Task::class) {
            /** @var Task|null $task */
            $task = Task::query()
                ->whereKey((int) $session->entity_id)
                ->where('apps_id', $session->apps_id)
                ->where('is_deleted', 0)
                ->first();

            return new self($task, $task?->plan);
        }

        if ($session->entity_namespace === Plan::class) {
            /** @var Plan|null $plan */
            $plan = Plan::query()
                ->whereKey((int) $session->entity_id)
                ->where('apps_id', $session->apps_id)
                ->where('is_deleted', 0)
                ->first();

            return new self(null, $plan);
        }

        return self::none();
    }

    /**
     * The same origin, with the plan's task this work is for: the one named, else the only one it can be.
     *
     * @throws ValidationException when the task named is not one this agent can work here
     */
    public function forTask(Agent $agent, ?int $taskId = null): self
    {
        if (! $this->isAPlanWithTasksToPick()) {
            return $this;
        }

        $open = $this->openTasksFor($agent);

        if ($taskId === null) {
            return $open->count() === 1 ? new self($open->first(), $this->plan) : $this;
        }

        $task = $open->find($taskId);

        if ($task === null) {
            throw new ValidationException(sprintf(
                'Task #%d is not an open task of yours on this plan. Those are: %s.',
                $taskId,
                $open->isEmpty() ? 'none' : self::describe($open),
            ));
        }

        return new self($task, $this->plan);
    }

    /** What to ask the agent when the work could be for more than one task; null when there is nothing to ask. */
    public function whichTask(Agent $agent): ?string
    {
        $open = $this->openTasksFor($agent);

        return $open->count() > 1
            ? 'This plan has several open tasks. Say which one this job is for: ' . self::describe($open) . '.'
            : null;
    }

    /** A coding job's own plan holds only the job itself, and what follows it is not its child. */
    private function isAPlanWithTasksToPick(): bool
    {
        return $this->task === null
            && $this->plan !== null
            && $this->plan->plan_type !== DispatchHarnessTaskAction::PLAN_TYPE;
    }

    /**
     * @return Collection<int, Task>
     */
    private function openTasksFor(Agent $agent): Collection
    {
        if (! $this->isAPlanWithTasksToPick()) {
            return new Collection();
        }

        return $this->plan->steps()
            ->open()
            ->notDeleted()
            ->where(
                fn (Builder $query): Builder => $query
                    ->whereNull('agent_id')
                    ->orWhere('agent_id', $agent->getId())
            )
            ->orderBy('sequence')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param Collection<int, Task> $tasks
     */
    private static function describe(Collection $tasks): string
    {
        return $tasks
            ->map(fn (Task $task): string => sprintf('#%d "%s"', $task->getId(), $task->title))
            ->implode(', ');
    }
}
