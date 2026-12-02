<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Capability;

use Baka\Support\Str;
use Kanvas\Intelligence\Agents\Laravel\Tools\Capability\LoadSkillTool as SkillLoader;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsRepeatCalls;
use Kanvas\NervousSystem\Capability\Enums\CapabilityFrameworkEnum;
use Laravel\Ai\Skills\Skill;
use Laravel\Ai\Tools\Request;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

/**
 * Neuron's door to the shared loader: same directory, same text as a Laravel agent. No #[AgentTool] —
 * a skill grant puts it on an agent, never the tool catalog.
 *
 * The repeat guard works on arrays and the loader answers text, so a first load is unwrapped back to
 * the loader's own text and only a repeat within the turn comes back as the guard's array.
 */
class LoadSkillTool extends Tool
{
    use GuardsRepeatCalls;
    use TrackByInputs;

    protected string $name = 'load_skill';

    protected ?string $description = 'Load one of your skills: a procedure this company wants followed for a kind of task. '
        . 'Your skills are listed in your instructions under load_skill. When a task matches one, load it '
        . 'and follow it instead of improvising. Pass `path` to read a file the skill lists.';

    private readonly SkillLoader $loader;

    /**
     * @param non-empty-list<Skill> $skills
     */
    public function __construct(Agent $agent, private readonly array $skills)
    {
        $this->loader = new SkillLoader($agent, $skills, CapabilityFrameworkEnum::NEURON);
        $this->initRepeatGuard();
    }

    public function directory(): string
    {
        return (string) $this->loader->description();
    }

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'name',
                type: PropertyType::STRING,
                description: 'The name of the skill to load.',
                required: true,
                enum: array_map(static fn (Skill $skill): string => $skill->name, $this->skills),
            ),
            new ToolProperty(
                name: 'path',
                type: PropertyType::STRING,
                description: 'A file path the skill lists, to read that file instead of the skill itself.',
                required: false,
            ),
        ];
    }

    /**
     * @return string|array<string, mixed>
     */
    public function __invoke(string $name, ?string $path = null): string|array
    {
        $path = Str::trimToNull($path);
        $arguments = $path === null ? ['name' => $name] : ['name' => $name, 'path' => $path];

        $result = $this->oncePerTurn($arguments, fn (): array => ['content' => (string) $this->loader->handle(new Request($arguments))]);

        return isset($result['repeat_call']) ? $result : $result['content'];
    }
}
