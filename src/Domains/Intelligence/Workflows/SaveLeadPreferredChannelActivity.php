<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Workflows;

use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\ChannelPreferenceService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;

#[WorkflowAction(
    name: 'Save Lead Preferred Channel',
    description: 'Records which channel a customer actually replied on, so later outreach uses the one they use. '
        . 'Writes to the lead and its person, or to the person alone when the message has no lead; sends nothing.',
)]
class SaveLeadPreferredChannelActivity extends KanvasActivity
{
    public $tries = 3;

    public function execute(Channel $channel, Apps $app, array $params): array
    {
        $this->overwriteAppService($app);
        $message = $params['message'] ?? null;

        if (! $message instanceof Message) {
            $messagesId = $params['messages_id'] ?? null;

            if (! $messagesId) {
                return $this->failWorkflow([
                    'message' => 'Message not found',
                    'entity' => null,
                ]);
            }

            $message = Message::find((int) $messagesId);

            if (! $message instanceof Message) {
                return $this->failWorkflow([
                    'message' => 'Message not found by messages_id',
                    'entity' => null,
                ]);
            }

            $belongsToChannel = $channel->messages()
                ->wherePivot('messages_id', $message->id)
                ->exists();

            if (! $belongsToChannel) {
                return $this->failWorkflow([
                    'message' => 'Message does not belong to the channel',
                    'entity' => null,
                ]);
            }
        }

        if ($message->message['from_ia'] ?? false) {
            return [
                'success' => true,
                'message' => 'Skipped: message is from agent (Sally)',
            ];
        }

        return $this->executeIntegration(
            entity: $channel,
            app: $app,
            integration: IntegrationsEnum::INTERNAL,
            integrationOperation: function () use ($message, $channel) {
                $messageEntity = $message->preferredEntity(Lead::class, People::class);

                if (! $messageEntity instanceof Lead && ! $messageEntity instanceof People) {
                    return $this->failWorkflow([
                        'message' => 'Message entity is not a Lead or a People',
                        'entity' => null,
                    ]);
                }

                if (! ChannelPreferenceService::isCustomerConversation($channel)) {
                    return $this->skipWorkflow('Channel is not a customer conversation');
                }

                if (! new ChannelPreferenceService($messageEntity)->rememberChannelUsed($channel)) {
                    return $this->skipWorkflow('Another write held the person: their preference was not saved');
                }

                return [
                    'success' => true,
                    'message' => 'Preferred channel saved successfully',
                    'lead_id' => $messageEntity instanceof Lead ? $messageEntity->getId() : null,
                    'people_id' => $messageEntity instanceof People
                        ? $messageEntity->getId()
                        : $messageEntity->people_id,
                    'channel_uuid' => $channel->uuid,
                ];
            },
            company: $channel->company,
        );
    }
}
