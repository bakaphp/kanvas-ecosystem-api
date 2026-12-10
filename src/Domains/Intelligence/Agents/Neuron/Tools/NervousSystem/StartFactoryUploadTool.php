<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem;

use Baka\Support\Str;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryStage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryEnvironmentEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryUploadPlatformEnum;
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

/**
 * An upload runs the app's own `eas:ship:<env>:<platform>` script, which builds it and sends it to the
 * stores, so it starts only on the person's own answers to "dev or prod?" and "iOS, Android or both?",
 * read off what they typed while asking for it. Those answers are the go-ahead: a model left to fill
 * them in would send a build to a store nobody chose, and the chat's earlier environment is not an answer.
 */
#[AgentTool(name: 'Start Factory Upload', category: 'nervous_system')]
class StartFactoryUploadTool extends Tool implements RequiresSystemAgent
{
    use HasKanvasContext;
    use ReportsToolOutcome;
    use ResolvesProjectForTool;
    use StartsFactoryStage;
    use TrackByInputs;

    /** "Upload it" → "Dev or prod? iOS, Android or both?" → "prod" → "ios": the answers are this recent. */
    private const int ANSWERED_WITHIN_MESSAGES = 3;

    protected string $name = 'start_factory_upload';

    protected ?string $description = 'Have the builder upload an app from the factory Mac to EAS: it runs the app\'s '
        . 'own eas:ship script from its package.json (yarn eas:ship:prod:ios and so on) on what the app\'s '
        . 'factory/integration branch holds, which builds it in Expo\'s cloud and sends it to TestFlight or the Play '
        . 'Store. This is "upload it", "upload the app to EAS", "ship it", "send it to TestFlight". It needs the '
        . 'person\'s two answers, typed by them when they ask: dev or prod, and iOS, Android or both. Until they '
        . 'gave both, ask "Dev or prod? iOS, Android or both?" (only what is missing) and call it with their answers; '
        . 'those answers are the go-ahead, ask nothing more. It changes no code; when the app is not ready to '
        . 'upload, the builder says what is missing, and a setting in the app is then a start_factory_fix.';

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
                description: 'dev or prod, as the person answered it.',
                required: true,
            ),
            new ToolProperty(
                name: 'platform',
                type: PropertyType::STRING,
                description: 'ios, android or both, as the person answered it.',
                required: true,
            ),
            new ToolProperty(
                name: 'repository',
                type: PropertyType::STRING,
                description: 'Only when the project does not know its app\'s repository yet: the app\'s folder name '
                    . 'on the factory Mac.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        int $project_id,
        ?string $environment = null,
        ?string $platform = null,
        ?string $repository = null
    ): array {
        if ($this->session === null) {
            return $this->denied('An upload starts only when a person asks for it in a chat, and this is not one.');
        }

        $answered = $this->lastTypedMessages(self::ANSWERED_WITHIN_MESSAGES);
        $saidEnvironment = $this->firstNamed($answered, FactoryEnvironmentEnum::lastDevOrProdIn(...));
        $saidPlatform = $this->firstNamed($answered, FactoryUploadPlatformEnum::namedIn(...));

        $unanswered = array_keys(array_filter([
            'Dev or prod?' => $saidEnvironment === null,
            'iOS, Android or both?' => $saidPlatform === null,
        ]));

        if ($unanswered !== []) {
            return $this->invalidArgs(
                'The person has not answered ' . implode(' ', $unanswered) . ' for this upload, and only they decide.',
                guidance: 'Nothing was started. Your whole reply is "' . implode(' ', $unanswered) . '", then call '
                    . 'it again with their answers. An environment from earlier in the chat is not an answer.'
            );
        }

        $disagrees = array_filter([
            'environment ' . $saidEnvironment->value => Str::trimToNull($environment) !== null
                && FactoryEnvironmentEnum::fromAsked($environment) !== $saidEnvironment,
            'platform ' . $saidPlatform->value => Str::trimToNull($platform) !== null
                && FactoryUploadPlatformEnum::fromAsked($platform) !== $saidPlatform,
        ]);

        if ($disagrees !== []) {
            return $this->invalidArgs(
                'The person answered ' . $saidEnvironment->value . ' and ' . $saidPlatform->label() . '.',
                guidance: 'Nothing was started. Call it again with ' . implode(' and ', array_keys($disagrees)) . '.'
            );
        }

        return $this->startStage(
            $project_id,
            $repository,
            fn (Project $project, string $repository): FactoryStage => FactoryStage::upload(
                $project,
                $repository,
                $saidEnvironment,
                $saidPlatform
            ),
            $saidEnvironment,
        );
    }

    /**
     * @template T
     *
     * @param list<string> $messages newest first
     * @param callable(string): (T|null) $read
     *
     * @return T|null
     */
    private function firstNamed(array $messages, callable $read): mixed
    {
        foreach ($messages as $words) {
            $named = $read($words);

            if ($named !== null) {
                return $named;
            }
        }

        return null;
    }
}
