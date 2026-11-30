<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Capability;

use Kanvas\Intelligence\Agents\Models\Agent;
use Laravel\Ai\Skills\Skill;
use NeuronAI\Tools\Toolkits\AbstractToolkit;
use Override;

/**
 * A toolkit rather than a line in instructions(): Neuron folds a toolkit's guidelines into the system
 * prompt itself, so every agent gets the directory, including the many that write their own
 * instructions() and never reach the shared builder.
 */
class SkillsToolkit extends AbstractToolkit
{
    private readonly LoadSkillTool $tool;

    /**
     * @param non-empty-list<Skill> $skills
     */
    public function __construct(Agent $agent, array $skills)
    {
        $this->tool = new LoadSkillTool($agent, $skills);
    }

    #[Override]
    public function guidelines(): ?string
    {
        return $this->tool->directory();
    }

    #[Override]
    public function provide(): array
    {
        return [$this->tool];
    }
}
