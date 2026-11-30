<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Services;

use Illuminate\Support\Carbon;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Capability\Enums\CapabilityFrameworkEnum;
use Kanvas\NervousSystem\Capability\Models\AgentSkill;
use Kanvas\NervousSystem\Capability\Models\Skill;
use Laravel\Ai\Skills\Skill as LoadableSkill;

/**
 * The one place a skill row becomes something an agent can load, for Neuron and Laravel alike.
 */
class AgentSkillService
{
    public function __construct(private readonly CapabilityProvider $capabilities = new CapabilityProvider())
    {
    }

    /**
     * `path: null` keeps the loader off disk.
     *
     * @return list<LoadableSkill>
     */
    public function skillsFor(Agent $agent, CapabilityFrameworkEnum $framework): array
    {
        return array_values(array_map(
            static fn (Skill $skill): LoadableSkill => new LoadableSkill(
                name: $skill->name,
                description: (string) $skill->description,
                instructions: $skill->instructions(),
                files: $skill->bundledFiles(),
            ),
            $this->served($agent, $framework),
        ));
    }

    public function recordUse(Agent $agent, CapabilityFrameworkEnum $framework, string $skillName): void
    {
        $skill = $this->served($agent, $framework)[$skillName] ?? null;
        if ($skill === null) {
            return;
        }

        $grant = AgentSkill::query()
            ->where('agent_id', $agent->getId())
            ->where('skill_id', $skill->getId())
            ->active();

        $grant->clone()->update(['last_used_at' => Carbon::now()]);
        // A learned skill stays only while the agent keeps using it.
        $grant->where('config->probation', true)
            ->update(['expires_at' => Carbon::now()->addDays(AgentSkill::PROBATION_DAYS)]);
    }

    /**
     * Laravel's LoadSkill keeps the first of two skills with one name and says nothing, so the company's
     * own skill is chosen here, before the loader ever sees both.
     *
     * @return array<string, Skill> by name, sorted
     */
    private function served(Agent $agent, CapabilityFrameworkEnum $framework): array
    {
        $byName = [];
        foreach ($this->capabilities->getActiveSkills($agent, $framework->value) as $skill) {
            if (blank($skill->instructions()) || blank($skill->description)) {
                continue;
            }

            $held = $byName[$skill->name] ?? null;
            if ($held === null || $held->isAppWide()) {
                $byName[$skill->name] = $skill;
            }
        }

        ksort($byName);

        return $byName;
    }
}
