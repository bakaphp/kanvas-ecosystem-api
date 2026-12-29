<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Mcp\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Mcp\Actions\RunApprovedMcpToolAction;
use Kanvas\NervousSystem\Capability\Enums\McpAsyncJobStatusEnum;
use Kanvas\NervousSystem\Capability\Models\McpAsyncJob;
use Throwable;

/**
 * One try: a call that timed out may still have published something, so it is reported, never repeated.
 */
class RunApprovedMcpToolJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    /**
     * @param array<string, mixed> $arguments
     */
    public function __construct(
        public readonly Apps $app,
        public readonly McpAsyncJob $call,
        public readonly array $arguments,
    ) {
        $this->onQueue('agent-chat');
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        new RunApprovedMcpToolAction($this->call, $this->arguments)->execute();
    }

    /** The worker died mid-call. Without this the task that asked would wait out the approval's deadline. */
    public function failed(?Throwable $exception): void
    {
        $this->overwriteAppService($this->app);
        $call = $this->call->refresh();

        if ($call->resumed_at !== null) {
            return;
        }

        // Already finished means only the agent was not told: the saved answer is the one it gets.
        if ($call->isRunning() || $call->awaitsApproval()) {
            $call->finish(
                McpAsyncJobStatusEnum::FAILED,
                error: 'Kanvas never got the answer (it may still have gone through: check before asking again)',
            );
        }

        ResumeAgentFromMcpAsyncJob::dispatch($this->app, $call);
    }
}
