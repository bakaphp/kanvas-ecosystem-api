<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Mcp\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Actions\Chat\WakeAgentInSessionAction;
use Kanvas\NervousSystem\Capability\Models\McpAsyncJob;
use Kanvas\NervousSystem\Plan\Actions\UpdateTaskStatusAction;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\RunTaskWorkerJob;
use Kanvas\NervousSystem\Plan\Models\Task;
use NeuronAI\Exceptions\RunInFlightException;

class ResumeAgentFromMcpAsyncJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    /**
     * Retries exist only for a busy thread or a task whose turn is still going, which release without
     * throwing; any real failure ends the job on the first exception, so a turn that already ran tools is
     * never run twice. One a minute, so they outlast the longest turn a worker is allowed (3750 seconds).
     */
    public int $tries = 70;

    public int $maxExceptions = 1;

    public int $backoff = 60;

    public function __construct(
        public readonly Apps $app,
        public readonly McpAsyncJob $asyncJob,
    ) {
        $this->onQueue('agent-chat');
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        $agent = $this->asyncJob->agent;
        $session = $this->asyncJob->resolveSession();
        $user = $this->asyncJob->user ?? $agent?->user;

        if ($agent === null || $session === null || $user === null) {
            Log::warning('MCP async job finished with no conversation to resume', [
                'mcp_async_job_id' => $this->asyncJob->getId(),
                'agents_id' => $this->asyncJob->agents_id,
                'session_uuid' => $this->asyncJob->session_uuid,
            ]);

            return;
        }

        $task = $this->asyncJob->task();

        if ($task !== null
            && DB::connection('intelligence')->transaction(fn (): bool => $this->resumeTask($task))) {
            return;
        }

        try {
            new WakeAgentInSessionAction(
                agent: $agent,
                session: $session,
                instruction: $this->asyncJob->resumeInstruction(),
                user: $user,
                verb: 'mcp-job-reply',
            )->execute();
            $this->asyncJob->claimResume();
        } catch (RunInFlightException) {
            $this->release($this->backoff);
        }
    }

    /**
     * A task is resumed by its worker, which records the outcome on the board; a plain reply would have no
     * channel to land in. It waits for the task to be parked, because until then the turn that started the
     * job is still running. The worker is queued inside the transaction: if that fails, the task is still
     * parked and its wake time still stands.
     *
     * @return bool false when the task is already closed, so the result goes to its conversation instead
     */
    private function resumeTask(Task $task): bool
    {
        // Locked, so a person closing the task, or a second job ending, is not overwritten.
        Task::query()->whereKey($task->getKey())->lockForUpdate()->first();
        $task->refresh();

        if ($task->isTerminal()) {
            return false;
        }

        if ($task->status !== TaskStatusEnum::WAITING->value && $this->attempts() < $this->tries) {
            $this->release($this->backoff);

            return true;
        }

        if (! $this->asyncJob->claimResume()) {
            return true;
        }

        $task = new UpdateTaskStatusAction(
            task: $task,
            newStatus: TaskStatusEnum::IN_PROGRESS,
            fromSync: true,
        )->execute();

        RunTaskWorkerJob::dispatch($task, $this->asyncJob->resumeInstruction());

        return true;
    }
}
