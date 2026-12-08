<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem;

use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryStage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryEnvironmentEnum;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\RequiresTurnConfirmation;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\StartsFactoryStage;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesProjectForTool;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Project\Models\Project;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

/**
 * A submission reaches Apple or Google and cannot be taken back, so it runs only after the person confirmed
 * it in a later message. A build alone goes to Expo's cloud and nowhere else, and starts right away.
 */
#[AgentTool(name: 'Start Factory Upload', category: 'nervous_system')]
class StartFactoryUploadTool extends Tool implements RequiresSystemAgent
{
    use HasKanvasContext;
    use RequiresTurnConfirmation;
    use ResolvesProjectForTool;
    use StartsFactoryStage;
    use TrackByInputs;

    protected string $name = 'start_factory_upload';

    protected ?string $description = 'Have the builder upload an app from the factory Mac: an EAS build in Expo\'s '
        . 'cloud of what the app\'s factory/integration branch holds, and with submit, its submission to TestFlight '
        . 'or the Play Store. This is "upload it", "ship it", "send it to TestFlight", "make a build". The profile is '
        . 'one of the app\'s eas.json build profiles: preview (an internal test build, the safe first try), '
        . 'development or production. A build starts right away. A submission goes to Apple or Google and cannot '
        . 'be undone: this tool first answers with a summary for the person to confirm, and only their yes in a new '
        . 'message, sent back with confirmation_token, starts it. It changes no code; when the app is not ready '
        . 'to upload, the builder says what is missing, and a setting in the app is then a start_factory_fix.';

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
                name: 'profile',
                type: PropertyType::STRING,
                description: 'The eas.json build profile: preview, development or production.',
                required: true,
            ),
            new ToolProperty(
                name: 'platform',
                type: PropertyType::STRING,
                description: 'android, ios or all.',
                required: true,
            ),
            new ToolProperty(
                name: 'submit',
                type: PropertyType::BOOLEAN,
                description: 'true to send the finished build to TestFlight or the Play Store; needs the person\'s '
                    . 'confirmation first.',
                required: false,
            ),
            new ToolProperty(
                name: 'confirmation_token',
                type: PropertyType::STRING,
                description: 'Only when this tool asked for confirmation and the person said yes in a new message: '
                    . 'the token it gave, with the exact same other arguments.',
                required: false,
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
        string $profile,
        string $platform,
        ?bool $submit = null,
        ?string $confirmation_token = null,
        ?string $repository = null
    ): array {
        $submit ??= false;

        if ($submit) {
            $unconfirmed = $this->requireConfirmation(
                action: 'submit',
                arguments: [
                    'project_id' => $project_id,
                    'profile' => $profile,
                    'platform' => $platform,
                ],
                confirmationToken: $confirmation_token,
                summary: sprintf(
                    'Build %s for %s from factory/integration on EAS and submit it to %s. A submission cannot be '
                        . 'taken back.',
                    $profile,
                    $platform,
                    match (strtolower($platform)) {
                        'ios' => 'TestFlight',
                        'android' => 'the Play Store',
                        default => 'TestFlight and the Play Store',
                    }
                ),
            );

            if ($unconfirmed !== null) {
                return $unconfirmed;
            }
        }

        return $this->startStage(
            $project_id,
            $repository,
            fn (Project $project, string $repository): FactoryStage => FactoryStage::upload(
                $project,
                $repository,
                $profile,
                $platform,
                $submit
            ),
            strtolower($profile) === 'production' ? FactoryEnvironmentEnum::PROD : FactoryEnvironmentEnum::DEV,
        );
    }

    #[Override]
    protected function confirmingUserId(): int
    {
        return $this->user->getId();
    }
}
