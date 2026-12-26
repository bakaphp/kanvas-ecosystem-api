<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Project\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Kanvas\Connectors\ClaudeAgent\Actions\StartHostedTaskSessionAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\CodingChatSettingEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Ledger\Enums\EventStatusEnum;
use Kanvas\NervousSystem\Plan\Actions\WaitOnBackgroundJobAction;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\ReportStuckPlanJob;
use Kanvas\NervousSystem\Plan\Jobs\RunTaskWorkerJob;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Project\Actions\PostProjectMessageAction;
use Kanvas\NervousSystem\Project\Jobs\Traits\DrivesAgentWake;
use Kanvas\NervousSystem\Project\Models\Project;
use Throwable;

/**
 * Wake the agent a task was ASSIGNED to, so it actually executes the work — the "and agents execute"
 * half of delegation. Dispatched by the assign-task tool. The assignee reads the task (with its plan
 * + project objective), does the work through the LLM, and reports on the project channel. Its own
 * task-status update depends on the tools it carries; the PM follows up on the next tick otherwise.
 */
class WakeAgentForTaskJob implements ShouldQueue
{
    use Dispatchable;
    use DrivesAgentWake;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    /** A wake that meets this task's overlap lock is dropped, so one that starts a held task comes after it. */
    public const int RESTART_DELAY_SECONDS = 5;

    public function __construct(
        public readonly Task $task,
    ) {
        $this->onQueue('nervous-system-project');
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            new WithoutOverlapping('task-wake-' . $this->task->getId())->dontRelease(),
        ];
    }

    public function handle(): void
    {
        $agent = $this->task->agent;
        $plan = $this->task->plan;

        if ($agent === null || $plan === null || $plan->project_id === null) {
            return;
        }

        $this->overwriteAppService($agent->app);

        // A factory agent has no board turn to take: its model is the opencode agent on the factory machine.
        // The task goes through the worker, which hands it to the factory and records what comes back.
        if ($agent->is_active && CodingChatSettingEnum::runsTaskInFactory($agent, $this->task->fullText())) {
            $this->handToTheFactory();

            return;
        }

        // Only active, tool-capable agents can execute board work. Machine runtimes (Hermes/OpenClaw)
        // self-drive elsewhere; CRM/Lead-context agents would fatal on a Task entity. assign_task
        // guards this; this is the safety net.
        if (! $agent->is_active || ! $agent->canExecuteBoardWork()) {
            return;
        }

        // Started now, it would find nothing to read: the step ahead has not produced it yet. A task already
        // under way was sent back on purpose, so it runs.
        if ($this->task->status === TaskStatusEnum::PENDING->value && $this->task->waitsOnEarlierTasks()) {
            $this->hold();

            return;
        }

        $project = Project::query()->where('id', $plan->project_id)->notDeleted()->first();
        if ($project === null) {
            return;
        }

        $owner = $agent->user;
        if ($owner === null) {
            return;
        }

        if ($agent->isHostedRuntime()) {
            $this->startHostedRun($agent, $project);

            return;
        }

        $session = $this->resolveSession();
        $basePayload = ['task_id' => $this->task->getId(), 'agent_id' => $agent->getId()];

        $wake = $this->runAgentWake(
            $agent,
            $session,
            $owner,
            $this->buildMessage($project),
            $project,
            'task.agent',
            $basePayload,
        );

        if ($wake === null) {
            return;
        }

        [$response, $durationMs] = $wake;

        $project->emitLedgerEvent(
            'task.agent.invoked',
            payload: $basePayload,
            durationMs: $durationMs,
        );

        new WaitOnBackgroundJobAction($this->task, $session)->execute();

        // Only for its own task: the plan's other pending ones may be with agents still on their turn.
        if ($this->task->refresh()->status === TaskStatusEnum::PENDING->value) {
            ReportStuckPlanJob::scheduleIfLeftIdle($plan, $agent, $response);
        }

        $reply = new PostProjectMessageAction(
            project: $project,
            verb: 'task-agent-reply',
            content: $response,
            author: $owner,
            fromIa: true,
            extraPayload: ['task_id' => $this->task->getId()],
        )->execute();

        $project->emitLedgerEvent(
            'task.agent.replied',
            payload: ['task_id' => $this->task->getId(), 'message_id' => $reply->getId()],
        );
    }

    /**
     * A hosted assignee runs asynchronously: open its session, say so, and return. Driving it
     * through the synchronous wake would block a worker for the length of the whole job — a queue
     * worker caps out around an hour and these can run longer.
     *
     * The reply is deliberately worded as a START. The task stays `in_progress` and only the poller
     * writes a terminal status; a wake that read as completion would have the PM report the work
     * done the moment it was handed over.
     */
    protected function startHostedRun(Agent $agent, Project $project): void
    {
        $basePayload = ['task_id' => $this->task->getId(), 'agent_id' => $agent->getId()];

        try {
            $sessionId = new StartHostedTaskSessionAction(
                task: $this->task,
                agent: $agent,
                brief: $this->buildMessage($project),
            )->execute();
        } catch (Throwable $e) {
            $project->emitLedgerEvent(
                'task.agent.invocation_failed',
                status: EventStatusEnum::ERROR,
                payload: $basePayload,
                error: ['message' => $e->getMessage(), 'class' => $e::class],
            );

            return;
        }

        $project->emitLedgerEvent(
            'task.agent.dispatched',
            payload: [...$basePayload, 'session_id' => $sessionId],
        );

        $reply = new PostProjectMessageAction(
            project: $project,
            verb: 'task-agent-started',
            content: sprintf(
                'Started work on task %d. This runs in the background and is NOT finished yet — '
                . 'progress appears on the plan and the task status changes when it is genuinely done.',
                $this->task->getId(),
            ),
            author: $agent->user,
            fromIa: true,
            extraPayload: [...$basePayload, 'session_id' => $sessionId],
        )->execute();

        $project->emitLedgerEvent(
            'task.agent.replied',
            payload: ['task_id' => $this->task->getId(), 'message_id' => $reply->getId()],
        );
    }

    protected function resolveSession(): Session
    {
        return Session::firstOrCreateForEntity($this->task, create: ['agents_id' => $this->task->agent_id]);
    }

    protected function buildMessage(Project $project): string
    {
        $plan = $this->task->plan;

        return sprintf(
            "[NS:task_assigned task_id=%d]\n\n"
            . 'You have been assigned this task. FIRST check your capability: you can only do what your '
            . 'available tools allow. If this task needs an ability you have no tool for (writing/deploying '
            . 'code, changing a database, sending email, calling an external system, files/servers), DO NOT '
            . 'pretend to do it or mark it done — set the task status to blocked with a clear reason naming '
            . 'the missing capability so the PM can reassign it. Otherwise do the work and set the task done. '
            . "Only mark done what you ACTUALLY completed with your tools.\n\n"
            . "Task: %s\n%s\nPlan: %s\nProject objective: %s\n",
            $this->task->getId(),
            $this->task->title,
            $this->task->description !== null && $this->task->description !== ''
                ? "Details: {$this->task->description}\n"
                : '',
            $plan?->title ?? '',
            $project->objective ?? '(not set)',
        );
    }

    /**
     * Once per task: a task already finished, or already waiting on its factory run, is not handed over
     * a second time when it is assigned again. A task assigned before the ones ahead of it are done
     * waits its turn: the task before it starts it when it ends (`StartHeldTasksAction`), so a
     * ticket's design, logic and ship steps never run at once on their shared branch.
     */
    private function handToTheFactory(): void
    {
        if ($this->task->isTerminal() || $this->task->children()->open()->exists()) {
            return;
        }

        if ($this->task->waitsOnEarlierTasks()) {
            $this->hold();

            return;
        }

        RunTaskWorkerJob::dispatch($this->task);
    }

    private function hold(): void
    {
        $this->task->queued_at = Carbon::now();
        $this->task->saveQuietly();

        $this->task->emitLedgerEvent('plan.task.queued', payload: [
            'task_id' => $this->task->getId(),
            'plan_id' => $this->task->plan_id,
            'sequence' => (int) $this->task->sequence,
        ]);

        // The step ahead ended between the check and the mark, so its end started nobody.
        if (! $this->task->waitsOnEarlierTasks() && $this->task->claimQueued()) {
            self::dispatch($this->task)->delay(self::RESTART_DELAY_SECONDS);
        }
    }
}
