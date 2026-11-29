<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Approvals;

use Baka\Users\Contracts\UserInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Kanvas\Approvals\Contracts\ApprovalHandlerInterface;
use Kanvas\Approvals\Contracts\ApprovalRejectionHandlerInterface;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Capability\Actions\GrantSkillToAgentAction;
use Kanvas\NervousSystem\Capability\Actions\UpdateSkillAction;
use Kanvas\NervousSystem\Capability\DataTransferObject\Skill as SkillData;
use Kanvas\NervousSystem\Capability\Enums\SkillProposalKindEnum;
use Kanvas\NervousSystem\Capability\Models\AgentSkill;
use Kanvas\NervousSystem\Capability\Models\Skill;

/**
 * Approving a proposal is what lets an agent's learning reach a prompt. A new skill is activated and
 * granted to the agent that learned it on probation; a revision replaces the live text and bumps the
 * version. The approver may edit the text first: `description` / `instructions` in the decision context
 * win over what the agent proposed.
 */
class SkillProposalApprovalHandler implements ApprovalHandlerInterface, ApprovalRejectionHandlerInterface
{
    public function handle(ApprovalRequest $request, ?UserInterface $approver): array
    {
        $skill = $this->skill($request);
        $kind = SkillProposalKindEnum::from((string) $request->payload['kind']);

        // The proposal was written against one state of the skill; applying it to another would silently
        // replace whatever a person changed in between.
        $proposedAgainst = $request->payload['revises_fingerprint'] ?? null;
        if ($kind === SkillProposalKindEnum::REVISION && $skill->revisionFingerprint() !== $proposedAgainst) {
            throw new ValidationException(sprintf(
                'Skill "%s" changed since this revision was proposed; nothing was applied.',
                $skill->name,
            ));
        }

        $text = Arr::only(
            [...(array) $request->payload, ...$request->decisionContext()],
            ['description', 'instructions'],
        );

        $skill = new UpdateSkillAction(
            $skill,
            SkillData::forUpdate($skill, $skill->app, [
                'description' => $text['description'],
                'definition' => [...(array) $skill->definition, 'instructions' => $text['instructions']],
                'version' => $kind === SkillProposalKindEnum::REVISION ? $skill->nextVersion() : $skill->version,
                'is_active' => true,
            ]),
            actorUserId: $approver?->getId(),
        )->execute();

        $result = ['skill_id' => $skill->getId(), 'kind' => $kind->value, 'version' => $skill->version];

        return $kind === SkillProposalKindEnum::NEW
            ? [...$result, ...$this->grantOnProbation($skill, $request, $approver)]
            : $result;
    }

    /**
     * Nothing to undo. A rejected draft stays inactive rather than deleted, so its name stays taken and
     * the nightly pass does not propose it again; an admin can still edit and activate it by hand.
     */
    public function reject(ApprovalRequest $request, ?UserInterface $approver, ?string $reason): array
    {
        return ['skill_id' => $request->entity_id, 'kept_inactive' => true];
    }

    /**
     * @return array{granted_to_agent_id: ?int, probation_until: ?string, grant_error?: string}
     */
    private function grantOnProbation(Skill $skill, ApprovalRequest $request, ?UserInterface $approver): array
    {
        $agent = Agent::query()
            ->whereKey((int) $request->payload['agent_id'])
            ->where('apps_id', $skill->apps_id)
            ->where('companies_id', $skill->companies_id)
            ->where('is_active', true)
            ->first();

        if (! $agent instanceof Agent) {
            return ['granted_to_agent_id' => null, 'probation_until' => null];
        }

        $until = Carbon::now()->addDays(AgentSkill::PROBATION_DAYS);

        try {
            new GrantSkillToAgentAction(
                agent: $agent,
                skill: $skill,
                grantedByUserId: $approver?->getId(),
                expiresAt: $until,
                config: ['probation' => true],
            )->execute();
        } catch (ValidationException $e) {
            // Approved and active either way; the agent is at its skill cap, so an admin assigns it.
            return ['granted_to_agent_id' => null, 'probation_until' => null, 'grant_error' => $e->getMessage()];
        }

        return ['granted_to_agent_id' => $agent->getId(), 'probation_until' => $until->toIso8601String()];
    }

    private function skill(ApprovalRequest $request): Skill
    {
        $skill = Skill::query()
            ->whereKey($request->entity_id)
            ->where('apps_id', $request->apps_id)
            ->where('companies_id', $request->companies_id)
            ->notDeleted()
            ->first();

        return $skill instanceof Skill
            ? $skill
            : throw new ValidationException('The proposed skill no longer exists.');
    }
}
