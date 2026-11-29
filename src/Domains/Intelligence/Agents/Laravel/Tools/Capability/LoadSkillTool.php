<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Laravel\Tools\Capability;

use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Capability\Enums\CapabilityFrameworkEnum;
use Kanvas\NervousSystem\Capability\Services\AgentSkillService;
use Laravel\Ai\Skills\Skill;
use Laravel\Ai\Tools\LoadSkill;
use Laravel\Ai\Tools\Request;
use Override;
use Stringable;

/**
 * The one skill loader, for both frameworks: the Neuron tool delegates here, so the directory and the
 * loaded text are the same everywhere. Added to a Laravel agent's tools directly, not through
 * `HasSkills`, whose `mergeInto()` would build a plain LoadSkill that never stamps the grant.
 *
 * Never build one with no skills: LoadSkill then falls back to reading `resource_path('skills')`.
 */
class LoadSkillTool extends LoadSkill
{
    /**
     * @param non-empty-list<Skill> $skills
     */
    public function __construct(
        private readonly Agent $agent,
        array $skills,
        private readonly CapabilityFrameworkEnum $framework = CapabilityFrameworkEnum::LARAVEL
    ) {
        parent::__construct($skills);
    }

    public function name(): string
    {
        return 'load_skill';
    }

    #[Override]
    public function handle(Request $request): Stringable|string
    {
        $result = parent::handle($request);

        $skill = $this->skills()->get((string) $request->string('name'));
        if ($skill instanceof Skill && $this->loaded($skill, $request, (string) $result)) {
            new AgentSkillService()->recordUse($this->agent, $this->framework, $skill->name);
        }

        return $result;
    }

    /**
     * LoadSkill answers a missing or unreadable file with prose instead of throwing, so success is the
     * file's own contents coming back.
     */
    private function loaded(Skill $skill, Request $request, string $result): bool
    {
        if (! $request->filled('path')) {
            return true;
        }

        $path = (string) $request->string('path');

        return array_key_exists($path, $skill->files) && $result === (string) $skill->files[$path];
    }
}
