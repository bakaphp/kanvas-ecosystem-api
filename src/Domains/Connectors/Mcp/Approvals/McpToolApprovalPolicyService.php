<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Mcp\Approvals;

use Kanvas\Approvals\Enums\ApprovalNotifyModeEnum;
use Kanvas\Approvals\Enums\ApprovalTriggerEnum;
use Kanvas\Approvals\Models\ApprovalPolicy;
use Kanvas\Approvals\Repositories\ApprovalPolicyRepository;
use Kanvas\NervousSystem\Capability\Models\McpAsyncJob;

/**
 * The policy behind every held MCP call. Auto-provisioned: with none, the call could never be approved. A
 * tenant may change the row; an existing one is never overwritten.
 */
final class McpToolApprovalPolicyService
{
    public const string APPROVAL_TYPE = 'mcp_tool_call';

    /** Past this the agent is told nobody answered, and carries on without it. */
    public const int EXPIRES_AFTER_HOURS = 72;

    public static function ensureFor(McpAsyncJob $call): ApprovalPolicy
    {
        return ApprovalPolicyRepository::findByType($call, self::APPROVAL_TYPE) ?? ApprovalPolicy::firstOrCreate(
            [
                'apps_id' => $call->apps_id,
                'companies_id' => $call->companies_id,
                'system_modules_id' => $call->approvalSystemModuleId(),
                'approval_type' => self::APPROVAL_TYPE,
            ],
            [
                'steps' => [[
                    'step' => 1,
                    'resolver' => 'company_owner',
                    'config' => [],
                    'required_approvals' => 1,
                ]],
                'handler' => McpToolApprovalHandler::class,
                'trigger' => ApprovalTriggerEnum::MANUAL,
                'reject_policy' => 'any',
                'allow_authority_override' => true,
                'notify' => ApprovalNotifyModeEnum::ALL->value,
                'expires_after_hours' => self::EXPIRES_AFTER_HOURS,
            ]
        );
    }
}
