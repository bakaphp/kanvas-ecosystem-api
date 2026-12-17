<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions;

use Illuminate\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Intelligence\Agents\Actions\Chat\AgentChatKernel;
use Kanvas\Intelligence\Agents\Helpers\ChatHelper;
use Kanvas\Social\Messages\Models\Message;
use Override;

class AIAssistAgentResponderAction extends BaseAgentChannelReplyAction
{
    protected string $messageTypeVerb = LeadMessageTypeEnum::AI_ASSIST->value;
    protected string $communicationChannel = 'ai-assist';
    protected bool $respectsLeadAiMode = false;
    protected bool $mirrorsReplyToLeadChannels = false;

    #[Override]
    public function execute(array $params = []): array
    {
        $lead = $this->leadInQuestion();

        $messageConversation = $this->message->message['content'];

        $responseContent = new AgentChatKernel(
            agent: $this->agent,
            session: $this->session,
            message: $messageConversation,
            // AI Assist acts on this user's instruction; the handler retains its own actingUser().
            user: $this->message->user,
            currentLead: $lead,
            sourceChannel: $this->channel,
            sourceMessage: $this->message,
            persistConversation: false,
        )->execute();

        $responseText = ChatHelper::extractTextFromResponse($responseContent);

        $reply = $this->createMessage(
            Str::markdown($responseText),
            'ai-assist',
            $this->message,
            $this->channel
        );

        $this->fileUnderChannelRecord($reply);

        return [
            'message' => $messageConversation,
            'responseText' => $responseContent,
        ];
    }

    /**
     * A reply copies the records its question names. A question typed on a person's channel can name
     * none, and its answer would then belong to nobody: it is the person's.
     */
    protected function fileUnderChannelRecord(Message $reply): void
    {
        $record = $this->session?->entity();

        if ($record instanceof People && $reply->entities()->isEmpty()) {
            $reply->addEntity($record);
        }
    }

    /**
     * The lead the assistant works this turn. On a lead's channel, that lead. On a person's channel,
     * the lead the message names, else the person's newest open lead, else none: the person has no lead.
     *
     * @throws ValidationException when neither the message nor the channel says who it is about
     */
    protected function leadInQuestion(): ?Lead
    {
        // The lead the message names, then whose channel this is, and only then whatever else the
        // message names: a message on a lead's channel that names just the person is about that lead.
        $entity = $this->message->entity(Lead::class)
            ?? $this->session?->entity()
            ?? $this->message->entity();

        return match (true) {
            $entity instanceof Lead => $entity,
            $entity instanceof People => LeadsRepository::getPeopleNewestOpenLead($entity),
            $entity === null => throw new ValidationException('No entity found'),
            default => null,
        };
    }
}
