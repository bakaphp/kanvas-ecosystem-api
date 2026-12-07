<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem;

use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryStage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryEnvironmentEnum;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\StartsFactoryStage;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesProjectForTool;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\NervousSystem\Project\Models\Project;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

#[AgentTool(name: 'Start Factory Fix', category: 'nervous_system')]
class StartFactoryFixTool extends Tool implements RequiresSystemAgent
{
    use HasKanvasContext;
    use ReportsToolOutcome;
    use ResolvesProjectForTool;
    use StartsFactoryStage;
    use TrackByInputs;

    protected string $name = 'start_factory_fix';

    protected ?string $description = 'Have the builder change an app\'s code on the factory Mac when no ticket of the '
        . 'approved plan covers it: fix a bug, change a value or a setting in the code, add something small the '
        . 'person asked for. The builder makes the change on a branch of its own, tests it on iOS and Android and '
        . 'lands it on the app\'s factory/integration branch; you are woken with its report. This is how code gets '
        . 'written: you never write code yourself, so "code it", "fix it", "change it" or "do it" about an app is '
        . 'this call, made right away without asking, never a search for a coding tool or another agent. Put '
        . 'everything the builder needs in request: the person\'s words, the exact values they gave, and what an '
        . 'earlier task already found.';

    public function __construct(
        private readonly ?Session $session = null,
    ) {
    }

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'project_id',
                type: PropertyType::INTEGER,
                description: 'The app\'s project: the one this conversation works on.',
                required: true,
            ),
            new ToolProperty(
                name: 'environment',
                type: PropertyType::STRING,
                description: 'The Kanvas its QA runs the app against: dev unless the person named prod, or local '
                    . 'when they said local. Leave it out for dev.',
                required: false,
            ),
            new ToolProperty(
                name: 'repository',
                type: PropertyType::STRING,
                description: 'Only when the project does not know its app\'s repository yet (the first stage of an app): the '
                    . 'app\'s repository name on the factory Mac, e.g. example-app. Leave it out after that; the '
                    . 'project remembers it.',
                required: false,
            ),
            new ToolProperty(
                name: 'short_name',
                type: PropertyType::STRING,
                description: 'A few words naming the change, e.g. "reader agent id". It names the branch.',
                required: true,
            ),
            new ToolProperty(
                name: 'request',
                type: PropertyType::STRING,
                description: 'What to change, in the person\'s words, with every value they gave and what is '
                    . 'already known about it.',
                required: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        int $project_id,
        string $short_name,
        string $request,
        ?string $environment = null,
        ?string $repository = null
    ): array {
        $environment = $this->environmentOrError($environment, FactoryEnvironmentEnum::DEV);

        if (is_array($environment)) {
            return $environment;
        }

        return $this->startStage(
            $project_id,
            $repository,
            fn (Project $project, string $repository): FactoryStage => FactoryStage::fix(
                $project,
                $repository,
                $short_name,
                $request,
                $environment
            ),
            $environment,
        );
    }
}
