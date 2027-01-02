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
use Kanvas\Intelligence\Agents\Services\ArtifactBlockService;
use Override;

class AIAssistAgentResponderAction extends BaseAgentChannelReplyAction
{
    protected string $messageTypeVerb = LeadMessageTypeEnum::AI_ASSIST->value;
    protected string $communicationChannel = 'ai-assist';
    protected bool $respectsLeadAiMode = false;
    protected bool $mirrorsReplyToLeadChannels = false;

    /** @var list<array<string, mixed>> the cards of the reply being filed */
    private array $artifacts = [];

    #[Override]
    public function execute(array $params = []): array
    {
        $lead = $this->currentLead();
        $this->linkQuestionToPerson();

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
            // The cards leave the text before it is filed (replyPayload), so a client that draws none shows no JSON.
            rendersArtifacts: true,
        )->execute();

        $written = ChatHelper::extractTextFromResponse($responseContent);
        // The cards first: the text clean-up drops the outer fences of a reply with two of them. A
        // reply inside a JSON envelope shows its cards only once it is unwrapped.
        $cards = new ArtifactBlockService();
        $reply = $cards->separate($responseContent);
        $reply = $reply['artifacts'] !== []
            ? [...$reply, 'text' => trim(ChatHelper::extractTextFromResponse($reply['text']))]
            : $cards->separate($written);
        $this->artifacts = $reply['artifacts'];
        // A reply that is only cards still needs words for the client that draws none. One with
        // nothing left to say at all is filed as it was written, so the person is not left unanswered.
        $responseText = $reply['text'] !== '' ? $reply['text'] : $this->cardTitles();

        if (trim($responseText) === '') {
            $this->artifacts = [];
            $responseText = $written;
        }

        $this->createMessage(
            Str::markdown($responseText),
            'ai-assist',
            $this->message,
            $this->channel
        );

        return [
            'message' => $messageConversation,
            'responseText' => $responseContent,
        ];
    }

    #[Override]
    protected function replyPayload(): array
    {
        return $this->artifacts === [] ? [] : ['artifacts' => $this->artifacts];
    }

    private function cardTitles(): string
    {
        // The record a card names stays in the text: the next turn reads the text, not the card.
        return implode("\n\n", array_filter(array_map(
            new ArtifactBlockService()->label(...),
            $this->artifacts
        )));
    }

    /**
     * On a person's channel the assistant reads its history by the person's record link, and a
     * question typed there can name no record: unlinked, it would be missing from the next turn.
     * The reply copies the question's links, so it is filed under the person too.
     */
    protected function linkQuestionToPerson(): void
    {
        $person = $this->session?->people();

        if ($person !== null) {
            $this->message->addEntity($person);
        }
    }

    /**
     * The lead this turn is about: the one the message names, else the channel's own record (a
     * message on a lead's channel that names just the person is about that lead), else whatever the
     * message names. A person stands for their newest open lead, and may have none.
     *
     * @throws ValidationException when neither the message nor the channel names a record
     */
    protected function currentLead(): ?Lead
    {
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
