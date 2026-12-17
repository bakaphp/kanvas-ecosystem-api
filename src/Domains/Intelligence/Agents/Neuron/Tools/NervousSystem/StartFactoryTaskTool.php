<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem;

use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryStage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryEnvironmentEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryProjectSettingEnum;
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

#[AgentTool(name: 'Start Factory Task', category: 'nervous_system')]
class StartFactoryTaskTool extends Tool implements RequiresSystemAgent
{
    use HasKanvasContext;
    use ReportsToolOutcome;
    use ResolvesProjectForTool;
    use StartsFactoryStage;
    use TrackByInputs;

    protected string $name = 'start_factory_task';

    protected ?string $description = 'Have the builder do a one-off job on an app\'s checkout on the factory Mac, '
        . 'outside the plan\'s tickets: run the app on iOS and Android, show or check a screen, take screenshots, '
        . 'look at an error on a device, switch the checkout to a branch the person wants to test (pass it as '
        . 'branch), or run a command they ask for on the checkout (reinstall node_modules or pods, clear caches, '
        . 'rebuild, run a script): pass their words as request. This is how you run an app or a command on the '
        . 'Mac: never answer that no tool can do it. It starts '
        . 'from the app\'s newest work, changes no code and lands nothing; its reply (with screenshots) is the '
        . 'answer, and you are woken with it. It runs against the dev or prod the person last named in this chat, '
        . 'until they name another, or local only when they say local. When they never named one, ask "dev or '
        . 'prod?" in one line and start it with their answer; otherwise start it right away, and tell the person '
        . 'in one line that it is starting and on which. Changing code is start_factory_fix, or '
        . 'start_factory_ticket for a ticket of the plan, never this. "Launch" '
        . 'can also mean publishing to the stores, which is start_factory_upload; when it is not clear, ask in one '
        . 'line.';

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
                name: 'repository',
                type: PropertyType::STRING,
                description: FactoryProjectSettingEnum::REPOSITORY_ARGUMENT,
                required: false,
            ),
            new ToolProperty(
                name: 'request',
                type: PropertyType::STRING,
                description: 'What the person asked, in their words, plus any detail they gave (platform, screen, '
                    . 'account).',
                required: true,
            ),
            new ToolProperty(
                name: 'environment',
                type: PropertyType::STRING,
                description: FactoryEnvironmentEnum::TOOL_ARGUMENT,
                required: false,
            ),
            new ToolProperty(
                name: 'branch',
                type: PropertyType::STRING,
                description: 'Only when the person names a branch to run, test or switch to ("change the branch to '
                    . 'X"): the checkout on the Mac is switched to it and the app runs from it. Without it the '
                    . 'app\'s newest work runs.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        int $project_id,
        string $request,
        ?string $environment = null,
        ?string $branch = null,
        ?string $repository = null
    ): array {
        $environment = $this->environmentOrError($environment);

        if (is_array($environment)) {
            return $environment;
        }

        return $this->startStage(
            $project_id,
            $repository,
            fn (Project $project, string $repository): FactoryStage => FactoryStage::task(
                $project,
                $repository,
                $request,
                $environment,
                $branch
            ),
            $environment,
        );
    }
}
