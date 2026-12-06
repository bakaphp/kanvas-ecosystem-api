<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Actions;

use Baka\Users\Contracts\UserInterface;
use Kanvas\Approvals\Enums\ApprovalOriginEnum;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Capability\Approvals\SkillProposalPolicyService;
use Kanvas\NervousSystem\Capability\DataTransferObject\Skill as SkillData;
use Kanvas\NervousSystem\Capability\Enums\CapabilityFrameworkEnum;
use Kanvas\NervousSystem\Capability\Enums\SkillProposalKindEnum;
use Kanvas\NervousSystem\Capability\Enums\SkillTypeEnum;
use Kanvas\NervousSystem\Capability\Models\Skill;

/**
 * Turns an agent's draft into a request a person must approve, whoever wrote it: the nightly pass or a
 * staff member who asked the agent in a conversation. A new skill is an inactive company draft. A
 * revision of a company skill the agent holds travels in the request, so the live text stays until
 * approved; one of an app-wide skill is a company draft that, once approved, overrides it for this
 * company only.
 */
class OpenSkillProposalAction
{
    /**
     * @param array{description: string, instructions: string} $draft
     * @param array<string, mixed> $provenance where the proposal came from, kept on the request
     */
    public function __construct(
        private readonly Agent $agent,
        private readonly string $name,
        private readonly ?Skill $existing,
        private readonly array $draft,
        private readonly ?UserInterface $requestedBy,
        private readonly array $provenance = [],
    ) {
    }

    public function execute(): ApprovalRequest
    {
        $kind = SkillProposalKindEnum::forExisting($this->existing);

        $data = new SkillData(
            app: $this->agent->app,
            name: $this->name,
            frameworks: $this->existing?->frameworks ?? [
                CapabilityFrameworkEnum::NEURON->value,
                CapabilityFrameworkEnum::LARAVEL->value,
            ],
            skillType: SkillTypeEnum::CUSTOM,
            description: $this->draft['description'],
            definition: [...(array) $this->existing?->definition, 'instructions' => $this->draft['instructions']],
            isActive: false,
            company: $this->agent->company,
        );
        $data->assertWithinLimits();

        /** @var Skill $skill */
        $skill = $kind === SkillProposalKindEnum::NEW ? new CreateSkillAction($data)->execute() : $this->existing;

        SkillProposalPolicyService::ensureFor($skill);

        return $skill->requestApproval(
            SkillProposalPolicyService::APPROVAL_TYPE,
            payload: [
                'kind' => $kind->value,
                'agent_id' => $this->agent->getId(),
                'agent_name' => $this->agent->name,
                'name' => $this->name,
                'description' => $this->draft['description'],
                'instructions' => $this->draft['instructions'],
                'revises_version' => $this->existing?->version,
                'revises_fingerprint' => $this->existing?->revisionFingerprint(),
                ...$this->provenance,
            ],
            requestedBy: $this->requestedBy,
            origin: ApprovalOriginEnum::AGENT,
        ) ?? throw new ValidationException(
            "No approval policy for skill {$skill->getId()}; the proposal cannot be approved."
        );
    }
}
