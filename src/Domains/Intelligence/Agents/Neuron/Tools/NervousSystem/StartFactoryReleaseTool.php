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

#[AgentTool(name: 'Start Factory Release', category: 'nervous_system')]
class StartFactoryReleaseTool extends Tool implements RequiresSystemAgent
{
    use HasKanvasContext;
    use ReportsToolOutcome;
    use ResolvesProjectForTool;
    use StartsFactoryStage;
    use TrackByInputs;

    protected string $name = 'start_factory_release';

    protected ?string $description = 'Finish an app\'s stage on the factory machine: the builder tests the unified app on '
        . 'the factory/integration branch, where every ticket landed (nothing lost or overwritten, the features '
        . 'working together on both platforms), adds the dated changelog, and opens the one pull request from that '
        . 'branch into develop. Call it once, when the last ticket of the approved plan has finished, without asking '
        . 'anyone, and list every ticket of the stage in notes: the person reviews and merges this pull request, '
        . 'not each ticket. Calling it again the same day returns the release already on the board.';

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
                description: 'The factory project.',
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
                name: 'notes',
                type: PropertyType::STRING,
                description: 'Every ticket of the stage, one per line: its number, short name and branch '
                    . '(ticket/<n>-<name>), plus any backend gap the tickets reported.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        int $project_id,
        ?string $notes = null,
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
            fn (Project $project, string $repository): FactoryStage => FactoryStage::release(
                $project,
                $repository,
                $notes,
                $environment
            ),
            $environment,
        );
    }
}
