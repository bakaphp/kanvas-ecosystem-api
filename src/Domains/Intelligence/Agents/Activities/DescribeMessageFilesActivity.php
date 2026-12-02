<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Activities;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Actions\DescribeMessageFilesAction;
use Kanvas\Intelligence\Agents\Enums\AgentRunConfigurationEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\AttachmentDescriptionService;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\KanvasActivity;

/**
 * An agent reads a conversation as text, so a file reaches it only as its description. Describing a
 * file when an agent answers its message misses every file nobody answered: a salesperson's picture
 * of an offer, a customer's photo while the AI is off, the other photos of a burst.
 */
#[WorkflowAction(
    name: 'Agents Describe Message Files',
    description: 'Writes a description of each picture, voice note or document saved on a message, so an agent '
        . 'that reads the conversation later knows what was sent (runs on the message attach-file event). A '
        . 'company with no agent and a file an agent sent are skipped',
)]
class DescribeMessageFilesActivity extends KanvasActivity
{
    private const int LOCK_SECONDS = 300;
    private const int LOCK_WAIT_SECONDS = 120;

    public $tries = 3;

    public function execute(Model $entity, Apps $app, array $params): array
    {
        $this->overwriteAppService($app);

        if (! $entity instanceof Message) {
            return $this->skipWorkflow('Not a message');
        }

        if (! $app->getBool(AgentRunConfigurationEnum::ATTACHMENT_DESCRIPTIONS->value, default: true)) {
            return $this->skipWorkflow('File descriptions are off for the app');
        }

        // An agent's own turns are replayed without their files.
        if (($entity->getMessage()['from_ia'] ?? false) === true) {
            return $this->skipWorkflow('An agent sent this file');
        }

        $agent = Agent::query()
            ->servingCompany($app, $entity->company)
            ->orderBy('id')
            ->first();

        if ($agent === null) {
            return $this->skipWorkflow('The company has no agent to read it');
        }

        try {
            $describer = AttachmentDescriptionService::forConversationFiles($agent, $entity->isFromHuman());
        } catch (ValidationException $e) {
            return $this->failWorkflow(['message' => $e->getMessage(), 'entity' => null]);
        }

        // Every file saved is one run, so a burst of photos is several runs on one message. Each waits
        // for the one before it and describes only what is still missing.
        $outcome = Cache::lock('describe-message-files:' . $entity->getId(), self::LOCK_SECONDS)
            ->block(
                self::LOCK_WAIT_SECONDS,
                fn (): array => new DescribeMessageFilesAction($entity->refresh(), $describer)->execute(),
            );

        if ($outcome['described'] === [] && $outcome['failed'] === []) {
            return $this->skipWorkflow('Every file is already described');
        }

        if ($outcome['described'] === []) {
            return $this->failWorkflow([
                'message' => 'No description could be written for: ' . implode(', ', $outcome['failed']),
                'entity' => null,
            ]);
        }

        return [
            'message' => 'Described: ' . implode(', ', $outcome['described']),
            'message_id' => $entity->getId(),
            ...$outcome,
        ];
    }
}
