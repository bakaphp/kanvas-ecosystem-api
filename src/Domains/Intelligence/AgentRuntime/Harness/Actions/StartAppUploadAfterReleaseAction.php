<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryStage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryEnvironmentEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryUploadPlatformEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\TaskDirectives;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;

/**
 * A finished release is a finished app, so its iOS and Android upload starts by itself, on the environment
 * the release ran on: its `Environment:` line, which the person named in the chat the release came from.
 * Nobody is asked again, and the upload reports to that same conversation. Returns what the orchestrator
 * tells the person about it; empty when the release did not finish every step.
 */
class StartAppUploadAfterReleaseAction
{
    public function __construct(
        private readonly Plan $release,
    ) {
    }

    public function execute(): string
    {
        $steps = $this->release->tasks()->whereNull('parent_task_id')->orderBy('sequence')->get();
        $orchestrator = $this->release->createdByAgent;
        $project = $this->release->project;

        if ($orchestrator === null
            || $project === null
            || $steps->isEmpty()
            || $steps->contains(fn (Task $step): bool => $step->status !== TaskStatusEnum::DONE->value)
        ) {
            return '';
        }

        $text = $steps->first()->fullText();
        $repository = TaskDirectives::repo($text);
        $environment = FactoryEnvironmentEnum::inTaskText($text);

        if ($repository === null || $environment === null || $environment === FactoryEnvironmentEnum::LOCAL) {
            return ' The app is done, but its upload did not start: the release ran on '
                . ($environment?->value ?? 'no named environment') . ', and an upload goes to dev or prod. Ask the '
                . 'person "Dev or prod? iOS, Android or both?" and start it with start_factory_upload.';
        }

        try {
            $upload = new StartFactoryStageAction(
                FactoryStage::upload(
                    $project,
                    $repository,
                    $environment,
                    FactoryUploadPlatformEnum::BOTH
                ),
                $orchestrator,
                $this->release->originSession,
            )->execute();
        } catch (ValidationException $e) {
            return ' The app is done, but its upload could not start: ' . $e->getMessage() . ' Tell the person.';
        }

        return sprintf(
            ' The app is done, so its upload started by itself as plan %d: the app\'s eas:ship scripts for iOS and '
                . 'Android on %s, from `%s`, sent to TestFlight and the Play Store. Tell the person, with the pull '
                . 'request, and do not start another upload.',
            $upload->getId(),
            $environment->value,
            FactoryStage::INTEGRATION_BRANCH,
        );
    }
}
