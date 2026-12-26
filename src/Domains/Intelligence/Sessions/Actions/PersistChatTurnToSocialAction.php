<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Sessions\Actions;

use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Actions\Communication\MarkLeadMessagesAsRespondedAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Guild\Leads\Services\LeadChannelService;
use Kanvas\Intelligence\Agents\Enums\AgentMessageTypeEnum;
use Kanvas\Intelligence\Agents\Helpers\ChatHelper;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Notifications\AgentReplyNotification;
use Kanvas\Intelligence\Sessions\Jobs\GenerateChannelTitleJob;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use Kanvas\Social\Channels\Actions\CreateChannelAction;
use Kanvas\Social\Channels\DataTransferObject\Channel as ChannelDto;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\AiChatMessagePayload;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Models\MessageType;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * Workflows are NOT fired on these messages: connectors fire AFTER_ADDING_MESSAGE_TO_CHANNEL
 * to trigger an auto-reply, but this turn is already the reply, so firing would loop.
 */
class PersistChatTurnToSocialAction
{
    protected string $messageTypeVerb = AgentMessageTypeEnum::CHAT->value;

    /**
     * Message count (user + assistant turns) at which we re-title the channel one final time from the
     * fuller conversation. Grows by 2 per turn, so 6 == the 3rd exchange — enough context to sharpen
     * the rough opening-line title without waiting so long the label feels stale.
     */
    protected const int REFINE_TITLE_AT_MESSAGE_COUNT = 6;

    /**
     * @param list<string> $images
     * @param list<Filesystem> $attachments Freshly uploaded files attached to the user prompt.
     * @param list<string> $documents Non-image native attachment URLs (audio / PDF) on the prompt.
     * @param Message|null $question The prompt, when it was saved and posted before the agent ran.
     */
    public function __construct(
        protected readonly Session $session,
        protected readonly Agent $agent,
        protected readonly Apps $app,
        protected readonly Companies $company,
        protected readonly Users $user,
        protected readonly string $userMessage,
        protected readonly string $assistantResponse,
        protected readonly array $images = [],
        protected readonly array $attachments = [],
        protected readonly ?Lead $currentLead = null,
        protected readonly array $documents = [],
        protected readonly ?Message $question = null,
    ) {
    }

    public function execute(): Message
    {
        $entity = $this->resolveEntity();
        $channel = $this->resolveChannel($entity);
        $type = MessageTypeService::getOrCreate($this->app, $this->messageTypeVerb);
        // Agent's own user → company AI user → human (last resort): message always has an author.
        $aiUser = $this->agent->user ?? $this->company->getAiAgentUser() ?? $this->user;

        $isAiAssist = $this->session->isAiAssist();
        $incoming = $this->question ?? new SaveChatQuestionAction(
            session: $this->session,
            agent: $this->agent,
            user: $this->user,
            message: $this->userMessage,
            images: $this->images,
            attachments: $this->attachments,
            documents: $this->documents,
        )->create();

        $reply = $this->createReply(
            $type,
            $aiUser,
            // The AI Assist feed shows the text as it is saved; other chats parse an envelope themselves.
            $isAiAssist
                ? ChatHelper::extractTextFromResponse($this->assistantResponse)
                : $this->assistantResponse,
            $incoming,
        );

        $reply->response_message_id = $incoming->getId();
        $reply->saveOrFail();

        if ($entity instanceof Model) {
            $incoming->addEntity($entity);
            $reply->addEntity($entity);
        }

        // AI Assist has a rule that answers whatever a person posts there; this turn is the answer.
        if ($this->question === null) {
            $isAiAssist
                ? $channel->addMessageWithoutRules($incoming, $this->user)
                : $channel->addMessage($incoming, $this->user);
        }

        $channel->addMessage($reply, $aiUser);

        $this->maybeGenerateChannelTitle($channel);

        // Staff talking to the assistant about the customer: it is on no customer conversation,
        // answers no customer message, and the rep has the feed open, so nothing is pushed.
        if ($isAiAssist) {
            return $reply;
        }

        // Internal system agents never post into the lead timeline (chat stays on the
        // user↔agent channel). Others fall back to the People's active Lead so a mid-turn
        // create_lead still hits the Lead channel.
        $resolvedLead = $this->agent->conversesWithUser()
            ? null
            : ($this->currentLead
                ?? match (true) {
                    $entity instanceof Lead => $entity,
                    $entity instanceof People => LeadsRepository::getPeopleActiveLead($entity),
                    default => null,
                });

        if ($resolvedLead !== null && ! ($entity instanceof Lead)) {
            $leadChannelService = new LeadChannelService();
            $leadChannelService->attachMessageToLeadChannel(
                $incoming,
                $resolvedLead,
                $this->app,
                $this->company,
                $this->user,
            );
            $leadChannelService->attachMessageToLeadChannel(
                $reply,
                $resolvedLead,
                $this->app,
                $this->company,
                $aiUser,
            );
        }

        if ($resolvedLead !== null) {
            new MarkLeadMessagesAsRespondedAction(
                $resolvedLead,
                $reply
            )->execute();
        }

        $this->user->notify(
            new AgentReplyNotification(
                $reply,
                $this->agent,
                $aiUser
            )
        );

        return $reply;
    }

    /**
     * ChatGPT-style two-pass auto-titling, both dispatched async so the LLM round-trip never delays
     * the reply:
     *   1. After the opening exchange, rename the still-default channel to a rough title distilled
     *      from that single turn — gives the conversation a label immediately.
     *   2. Once the chat has enough turns (REFINE_TITLE_AT_MESSAGE_COUNT), re-title it one final time
     *      from the fuller conversation, then lock it. This also catches up channels that never got a
     *      first title (predate the feature, or their first-pass job failed) — as long as they still
     *      carry a system-default name. A human rename in between wins and cancels the refine
     *      (GenerateChannelTitleAction::canTitle checks the name is still ours or a default).
     *
     * @todo Extend auto-titling to connector channels (Slack/WhatsApp/email) — those persist via
     *       BaseAgentChannelReplyAction and skip this action, so they never get titled today.
     */
    protected function maybeGenerateChannelTitle(Channel $channel): void
    {
        $messageCount = $channel->messages()->count();
        $hasDefaultName = GenerateChannelTitleAction::hasDefaultName($channel);

        if ($messageCount >= self::REFINE_TITLE_AT_MESSAGE_COUNT
            && (GenerateChannelTitleAction::canRefine($channel) || $hasDefaultName)) {
            GenerateChannelTitleJob::dispatch(
                $channel,
                $this->userMessage,
                $this->assistantResponse,
                refine: true,
            );

            return;
        }

        if ($hasDefaultName && $messageCount <= 2) {
            GenerateChannelTitleJob::dispatch(
                $channel,
                $this->userMessage,
                $this->assistantResponse,
            );
        }
    }

    protected function resolveEntity(): ?Model
    {
        try {
            return $this->session->entity();
        } catch (Throwable) {
            return null;
        }
    }

    protected function resolveChannel(?Model $entity): Channel
    {
        if ($this->session->channel instanceof Channel) {
            return $this->session->channel;
        }

        $entityId = (int) ($entity?->getId() ?? $this->user->getId());
        $slug = SessionChannelService::createChannelSlug(
            'ai-assist',
            (int) $this->agent->getId() . '-' . $entityId
        );

        $channel = new CreateChannelAction(
            new ChannelDto(
                apps: $this->app,
                companies: $this->company,
                users: $this->user,
                name: 'AI chat with ' . $this->agent->name,
                description: 'AI conversation with agent ' . $this->agent->name,
                entity_id: $entityId,
                entity_namespace: $entity !== null ? $entity::class : Users::class,
                slug: $slug,
            )
        )->execute();

        $this->session->channel_id = $channel->getId();
        $this->session->saveOrFail();

        return $channel;
    }

    protected function createReply(
        MessageType $type,
        Users $author,
        string $content,
        Message $parent
    ): Message {
        $input = new MessageInput(
            app: $this->app,
            company: $this->company,
            user: $author,
            type: $type,
            message: AiChatMessagePayload::from([
                'content' => $content,
                'from_me' => true,
                'from_ia' => true,
                'session_id' => $this->session->uuid,
                'agent_id' => (int) $this->agent->getId(),
            ])->toArray(),
            parent_id: $parent->getId(),
            is_public: 1,
        );

        $action = new CreateMessageAction($input);
        $action->runWorkflow = false;

        return $action->execute();
    }
}
