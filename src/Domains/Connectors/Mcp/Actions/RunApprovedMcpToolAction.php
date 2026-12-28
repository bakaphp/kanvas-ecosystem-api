<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Mcp\Actions;

use Kanvas\Connectors\Mcp\Jobs\ResumeAgentFromMcpAsyncJob;
use Kanvas\Connectors\Mcp\Services\McpConnectionService;
use Kanvas\NervousSystem\Capability\Enums\McpAsyncJobStatusEnum;
use Kanvas\NervousSystem\Capability\Models\McpAsyncJob;
use NeuronAI\MCP\McpTransportInterface;
use Throwable;

/** Runs the call a person approved, with the arguments they read, and hands the agent the answer. */
class RunApprovedMcpToolAction
{
    /**
     * @param array<string, mixed> $arguments
     */
    public function __construct(
        private readonly McpAsyncJob $call,
        private readonly array $arguments,
        private readonly ?McpTransportInterface $transport = null,
    ) {
    }

    public function execute(): McpAsyncJob
    {
        $agent = $this->call->agent;
        $integration = $this->call->integration;

        if ($agent === null || ! $this->call->claimApprovedRun()) {
            return $this->call;
        }

        if ($integration === null) {
            return $this->end(McpAsyncJobStatusEnum::FAILED, error: 'the server is no longer connected');
        }

        $connection = new McpConnectionService($agent, $integration, $this->transport);

        // Either may have changed since the agent asked.
        if (! $connection->isEnabled() || $connection->config()->isExcluded($this->call->start_tool)) {
            return $this->end(McpAsyncJobStatusEnum::FAILED, error: 'the tool is no longer available to you');
        }

        $this->call->emitLedgerEvent('mcp.tool.invoked', payload: [
            'remote_tool' => $this->call->start_tool,
            'approved' => true,
        ]);

        try {
            $answer = $connection->connector()->callRemoteTool($this->call->start_tool, $this->arguments);
        } catch (Throwable $e) {
            report($e);

            return $this->end(
                McpAsyncJobStatusEnum::FAILED,
                error: $e->getMessage() . ' (it may still have gone through: check before asking again)',
            );
        }

        if ($answer->isError()) {
            return $this->end(McpAsyncJobStatusEnum::FAILED, error: $answer->getText());
        }

        try {
            $started = new StartMcpAsyncJobAction(
                agent: $agent,
                integration: $integration,
                remoteToolName: $this->call->start_tool,
                content: $answer,
                sessionUuid: $this->call->session_uuid,
                usersId: $this->call->users_id,
            )->execute();
        } catch (Throwable $e) {
            // The call went through: the agent gets the vendor's own answer instead of a failure.
            report($e);
            $started = null;
        }

        if ($started !== null) {
            // The job it started resumes the agent when it ends; this one has nothing to say before that.
            $this->call->finish(McpAsyncJobStatusEnum::COMPLETED, result: $answer->getText());
            $this->call->claimResume();

            return $this->call;
        }

        return $this->end(McpAsyncJobStatusEnum::COMPLETED, result: $answer->getText());
    }

    private function end(McpAsyncJobStatusEnum $status, ?string $result = null, ?string $error = null): McpAsyncJob
    {
        $this->call->finish($status, result: $result, error: $error);

        ResumeAgentFromMcpAsyncJob::dispatch($this->call->agent->app, $this->call);

        return $this->call;
    }
}
