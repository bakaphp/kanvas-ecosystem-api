<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Actions;

use Baka\Support\Str;
use Kanvas\Approvals\Enums\ApprovalStatusEnum;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Capability\Approvals\SkillProposalPolicyService;
use Kanvas\NervousSystem\Capability\Enums\SkillConfigurationEnum;
use Kanvas\NervousSystem\Capability\Models\Skill;
use Kanvas\Users\Models\Users;

/**
 * A staff member asked the agent to keep what it was just taught as a skill. The agent writes the text
 * in the turn; nothing reaches a prompt until the company's owner or an admin approves it, as on the
 * nightly path. A person asked, so there is no recurrence gate, and a name the agent cannot propose is
 * refused with the reason rather than skipped.
 */
class ProposeSkillFromConversationAction
{
    public const string SOURCE = 'conversation';

    /** Each one waits on a person; a teammate who asks often must not bury the owner's queue. */
    public const int MAX_OPEN_PER_AGENT = 3;

    public function __construct(
        private readonly Agent $agent,
        private readonly Users $requestedBy,
        private readonly string $name,
        private readonly string $description,
        private readonly string $instructions,
        private readonly ?string $reason = null,
        private readonly ?Session $session = null,
    ) {
    }

    public function execute(): ApprovalRequest
    {
        if (! $this->agent->app->getBool(SkillConfigurationEnum::PROPOSALS->value, default: true)) {
            throw new ValidationException('Skill proposals are turned off for this app.');
        }

        // Only the company's own people teach its agents: a customer or an app user who reached an
        // internal agent is a person, but not one whose procedure the company has agreed to follow.
        if (! $this->requestedBy->isMemberOf($this->agent->company)) {
            throw new ValidationException('Only a member of the company can ask an agent to save a skill.');
        }

        $name = Str::slug($this->name);
        if (preg_match(Skill::NAME_PATTERN, $name) !== 1) {
            throw new ValidationException(
                'A skill name is lowercase words joined by hyphens, at most 64 characters, e.g. "fleet-quote".'
            );
        }

        $existing = $this->existingSkill($name);
        $this->assertBelowOpenProposalCap();

        return new OpenSkillProposalAction(
            agent: $this->agent,
            name: $name,
            existing: $existing,
            draft: ['description' => $this->description, 'instructions' => $this->instructions],
            requestedBy: $this->requestedBy,
            provenance: [
                'source' => self::SOURCE,
                'requested_by_user_id' => $this->requestedBy->getId(),
                'reason' => $this->reason,
                'session_id' => $this->session?->getId(),
            ],
        )->execute();
    }

    /**
     * The same names the nightly path accepts: a new one, or a live skill the agent holds with no
     * proposal open. A draft, a rejected draft or a skill the agent was never given belongs to an admin.
     */
    private function existingSkill(string $name): ?Skill
    {
        $existing = Skill::query()
            ->availableTo($this->agent)
            ->where('name', $name)
            ->notDeleted()
            ->orderByDesc('companies_id')
            ->first();

        if ($existing === null) {
            return null;
        }

        if ($existing->pendingApproval(SkillProposalPolicyService::APPROVAL_TYPE) !== null) {
            throw new ValidationException("A proposal for the skill \"{$name}\" is already waiting for approval.");
        }

        if (! $existing->is_active) {
            throw new ValidationException(
                "A skill named \"{$name}\" exists but is switched off; an admin can edit and turn it on."
            );
        }

        if (! $existing->isHeldBy($this->agent)) {
            throw new ValidationException(
                "A skill named \"{$name}\" exists but is not assigned to this agent; ask an admin to assign it."
            );
        }

        return $existing;
    }

    private function assertBelowOpenProposalCap(): void
    {
        $open = ApprovalRequest::query()
            ->where('apps_id', $this->agent->apps_id)
            ->where('companies_id', $this->agent->companies_id)
            ->where('approval_type', SkillProposalPolicyService::APPROVAL_TYPE)
            ->where('status', ApprovalStatusEnum::PENDING)
            ->where('payload->agent_id', $this->agent->getId())
            ->where('payload->source', self::SOURCE)
            ->count();

        if ($open >= self::MAX_OPEN_PER_AGENT) {
            throw new ValidationException(sprintf(
                '%d skills this agent was asked to save are already waiting for approval; '
                . 'one must be approved or rejected first.',
                $open,
            ));
        }
    }
}
