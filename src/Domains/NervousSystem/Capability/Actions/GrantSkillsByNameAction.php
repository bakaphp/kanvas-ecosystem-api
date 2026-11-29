<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Actions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Capability\Models\Skill;

/**
 * Grants skills named in setup config (an onboarding catalog item). The company's own skill of a name
 * wins over the app-wide one; a released skill the app does not have yet is installed first. A name
 * that cannot be granted comes back as a note, so setup reports it instead of failing.
 */
class GrantSkillsByNameAction
{
    /**
     * @param list<string> $names
     */
    public function __construct(
        private readonly Agent $agent,
        private readonly array $names,
        private readonly ?int $grantedByUserId = null
    ) {
    }

    /**
     * @return list<string> why a skill was not granted, one line per name
     */
    public function execute(): array
    {
        $notes = [];
        foreach (array_unique($this->names) as $name) {
            try {
                $this->grant($name);
            } catch (ValidationException $e) {
                $notes[] = sprintf('Skill "%s" not granted: %s', $name, $e->getMessage());
            }
        }

        return $notes;
    }

    private function grant(string $name): void
    {
        $skill = $this->available($name);
        if ($skill === null && InstallReleasedSkillAction::isReleased($name)) {
            $skill = new InstallReleasedSkillAction($this->agent->app, $name)->execute();
        }

        if ($skill === null) {
            throw new ValidationException('no such skill in this app.');
        }

        if (! $skill->isHeldBy($this->agent)) {
            new GrantSkillToAgentAction($this->agent, $skill, $this->grantedByUserId)->execute();
        }
    }

    private function available(string $name): ?Skill
    {
        return Skill::query()
            ->availableTo($this->agent)
            ->where('name', $name)
            ->active()
            ->orderByDesc('companies_id')
            ->first();
    }
}
