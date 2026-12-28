<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Mcp\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Kanvas\Approvals\Enums\ApprovalOriginEnum;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Connectors\Mcp\Approvals\McpToolApprovalPolicyService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Capability\Enums\McpAsyncJobStatusEnum;
use Kanvas\NervousSystem\Capability\Models\McpAsyncJob;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Models\Integrations;
use Throwable;

/**
 * Holds one MCP call until a person approves it. It is kept as a background job, so the task that asked is
 * parked and resumed the same way while the rest of the team works. The arguments are frozen on the request:
 * what runs is what the person read.
 *
 * Asking again for a call that is waiting, running or was declined returns that one, so an agent cannot ask its way to
 * a yes.
 */
class RequestMcpToolApprovalAction
{
    /**
     * @param array<string, mixed> $arguments
     */
    public function __construct(
        private readonly Agent $agent,
        private readonly Integrations $integration,
        private readonly string $remoteToolName,
        private readonly array $arguments,
        private readonly string $sessionUuid,
        private readonly ?int $usersId = null,
    ) {
    }

    public function execute(): McpAsyncJob
    {
        $externalId = McpAsyncJob::APPROVAL_PREFIX
            . hash('sha256', $this->remoteToolName . json_encode($this->arguments, JSON_THROW_ON_ERROR));

        /** @var McpAsyncJob|null $asked */
        $asked = McpAsyncJob::query()
            ->where('integrations_id', $this->integration->getId())
            ->where('external_id', $externalId)
            ->where('agents_id', $this->agent->getId())
            ->where('session_uuid', $this->sessionUuid)
            ->whereIn('status', [
                McpAsyncJobStatusEnum::AWAITING_APPROVAL->value,
                McpAsyncJobStatusEnum::RUNNING->value,
                McpAsyncJobStatusEnum::DECLINED->value,
            ])
            ->latest('id')
            ->first();

        if ($asked !== null) {
            return $asked;
        }

        $call = new McpAsyncJob();
        $call->apps_id = $this->agent->apps_id;
        $call->companies_id = $this->agent->companies_id;
        $call->agents_id = $this->agent->getId();
        $call->integrations_id = $this->integration->getId();
        $call->users_id = $this->usersId;
        $call->session_uuid = $this->sessionUuid;
        $call->start_tool = $this->remoteToolName;
        $call->external_id = $externalId;
        $call->status = McpAsyncJobStatusEnum::AWAITING_APPROVAL->value;
        $call->expires_at = Carbon::now()->addHours(McpToolApprovalPolicyService::EXPIRES_AFTER_HOURS);
        $call->saveOrFail();

        try {
            $request = $this->openRequest($call);
        } catch (Throwable $e) {
            // Left waiting, it would park the task on an answer nobody was asked for.
            $call->finish(McpAsyncJobStatusEnum::FAILED, error: 'no approval could be opened');
            $call->claimResume();

            throw $e;
        }

        // A tenant's own policy may wait longer; the parked task waits past it. The expiry sweep is hourly.
        $call->expires_at = ($request->expires_at ?? Carbon::now()->addDays(30))->copy()->addHour();
        $call->saveOrFail();

        return $call;
    }

    private function openRequest(McpAsyncJob $call): ApprovalRequest
    {
        $policy = McpToolApprovalPolicyService::ensureFor($call);
        $preview = (string) json_encode($this->arguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $call->requestApproval(
            McpToolApprovalPolicyService::APPROVAL_TYPE,
            payload: [
                'agent_id' => $this->agent->getId(),
                'agent_name' => $this->agent->name,
                'server' => $this->integration->name,
                'tool' => $this->remoteToolName,
                'arguments' => $this->arguments,
                'preview' => Str::limit($preview, 300),
            ],
            requestedBy: $this->usersId !== null ? Users::query()->whereKey($this->usersId)->first() : null,
            origin: ApprovalOriginEnum::AGENT,
        ) ?? throw new ValidationException("Approval policy {$policy->getId()} is off; the call cannot be approved.");
    }
}
