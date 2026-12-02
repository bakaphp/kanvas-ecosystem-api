<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Approvals;

use Kanvas\Approvals\Enums\ApprovalTriggerEnum;
use Kanvas\Approvals\Models\ApprovalPolicy;
use Kanvas\Approvals\Repositories\ApprovalPolicyRepository;
use Kanvas\NervousSystem\Capability\Models\Skill;

/**
 * The policy behind every skill an agent proposes. Auto-provisioned like the agent-message one: a
 * proposal with no policy would be a draft nobody can approve. A tenant may tighten the row; nothing
 * here overwrites an existing one.
 */
final class SkillProposalPolicyService
{
    public const string APPROVAL_TYPE = 'skill_proposal';

    public static function ensureFor(Skill $skill): ApprovalPolicy
    {
        return ApprovalPolicyRepository::findByType($skill, self::APPROVAL_TYPE) ?? ApprovalPolicy::firstOrCreate(
            [
                'apps_id' => $skill->apps_id,
                'companies_id' => $skill->companies_id,
                'system_modules_id' => $skill->approvalSystemModuleId(),
                'approval_type' => self::APPROVAL_TYPE,
            ],
            [
                'steps' => [[
                    'step' => 1,
                    'resolver' => 'company_owner',
                    'config' => [],
                    'required_approvals' => 1,
                ]],
                'handler' => SkillProposalApprovalHandler::class,
                'trigger' => ApprovalTriggerEnum::MANUAL,
                'reject_policy' => 'any',
                // Review of text an agent will follow, not a financial control: any owner or admin of the
                // company may take it, and the approvals domain records that they did.
                'allow_authority_override' => true,
                // Rare (one per agent per week at most) and nothing else tells a person it is waiting.
                'notify' => 'all',
                'expires_after_hours' => null,
            ]
        );
    }
}
