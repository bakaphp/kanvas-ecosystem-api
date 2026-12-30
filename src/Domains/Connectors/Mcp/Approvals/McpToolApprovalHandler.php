<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Mcp\Approvals;

use Baka\Users\Contracts\UserInterface;
use Kanvas\Approvals\Contracts\ApprovalHandlerInterface;
use Kanvas\Approvals\Contracts\ApprovalRejectionHandlerInterface;
use Kanvas\Approvals\Contracts\ApprovalWithdrawalHandlerInterface;
use Kanvas\Approvals\Enums\ApprovalStatusEnum;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Connectors\Mcp\Jobs\ResumeAgentFromMcpAsyncJob;
use Kanvas\Connectors\Mcp\Jobs\RunApprovedMcpToolJob;
use Kanvas\Exceptions\ValidationException;
use Kanvas\NervousSystem\Capability\Enums\McpAsyncJobStatusEnum;
use Kanvas\NervousSystem\Capability\Models\McpAsyncJob;
use Override;

/**
 * Every answer, yes, no or none, ends with the agent being resumed: its task is parked on this request.
 */
class McpToolApprovalHandler implements ApprovalHandlerInterface, ApprovalRejectionHandlerInterface, ApprovalWithdrawalHandlerInterface
{
    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function handle(ApprovalRequest $request, ?UserInterface $approver): array
    {
        $call = $this->call($request);

        RunApprovedMcpToolJob::dispatch($call->agent->app, $call, (array) ($request->payload['arguments'] ?? []))
            ->afterCommit();

        return ['queued' => true, 'tool' => $call->start_tool];
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function reject(ApprovalRequest $request, ?UserInterface $approver, ?string $reason): array
    {
        $this->decline($this->call($request), $reason);

        return ['ran' => false];
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function withdrawn(ApprovalRequest $request, ?string $reason): array
    {
        $this->decline(
            $this->call($request),
            $request->status === ApprovalStatusEnum::EXPIRED ? 'nobody answered in time' : $reason,
        );

        return ['ran' => false];
    }

    private function decline(McpAsyncJob $call, ?string $reason): void
    {
        $call->finish(McpAsyncJobStatusEnum::DECLINED, error: $reason);

        if ($call->agent !== null) {
            ResumeAgentFromMcpAsyncJob::dispatch($call->agent->app, $call)->afterCommit();
        }
    }

    private function call(ApprovalRequest $request): McpAsyncJob
    {
        $call = McpAsyncJob::query()
            ->whereKey($request->entity_id)
            ->where('apps_id', $request->apps_id)
            ->where('companies_id', $request->companies_id)
            ->where('status', McpAsyncJobStatusEnum::AWAITING_APPROVAL->value)
            ->first();

        return $call instanceof McpAsyncJob && $call->agent !== null
            ? $call
            : throw new ValidationException('The call this approval was for is no longer waiting.');
    }
}
