<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Stores;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\LeadChannelService;
use Kanvas\Intelligence\Agents\ChatHistory\LeadLabel;
use Kanvas\Intelligence\Agents\Enums\AgentMessageTypeEnum;
use Kanvas\Intelligence\Agents\Helpers\ConversationUsageSqlHelper;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\AttachmentDescriptionService;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Models\AppModuleMessage;
use Kanvas\Social\Messages\Models\Message as SocialMessage;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Kanvas\Users\Models\Users;
use NeuronAI\Chat\Enums\MessageRole;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;
use Override;

/**
 * Loads history via entity-keyed AppModuleMessage lookup (polymorphic many-to-many) rather than
 * reading from the channel pivot. Chosen so the agent's memory rolls up every comms channel for the
 * same Lead/People — AI chat + Mailgun emails + Twilio SMS + WhatsApp etc. — into one timeline.
 *
 * The thread id the agent passes is never a load filter here: on a channel it is the entity uuid, and
 * narrowing by it would hide every row written before the thread was bound. Only a session-shaped
 * thread (userChat) narrows the load, through $sessionThreadId.
 *
 * TODO(revisit): with the People + Lead channels now populated and backfilled by
 * Pe/LeadChannelService, this loader could switch to reading directly from the People channel pivot
 * for a simpler single-source-of-truth model. Cost of switching: lose external-connector message
 * rollup (anything attached via addEntity but never put in a channel).
 */
class EntityRollupMessageStore extends KanvasMessageStore
{
    private const string AGENT_VERB = 'agent';
    private const string USER_VERB = 'user';

    /** What LeadMessageTypeEnum::AI_ASSIST was until it matched its writers; a row may carry it. */
    private const string LEGACY_AI_ASSIST_VERB = 'ai_assist';

    /** Rows the agent writes for itself on a record's channels; never history, never knowledge. */
    public const array INTERNAL_VERBS = [
        LeadMessageTypeEnum::NOTES->value,
        LeadMessageTypeEnum::AI_ASSIST->value,
        self::LEGACY_AI_ASSIST_VERB,
        LeadMessageTypeEnum::INTERNAL->value,
        LeadMessageTypeEnum::CONVERSATION_SUMMARY->value,
        AgentMessageTypeEnum::AGENT_SUMMARY->value,
    ];

    public function __construct(
        private readonly Apps $app,
        private readonly Companies $company,
        private readonly Users $user,
        private readonly Model $entity,
        private readonly ?string $sessionThreadId = null,
        private readonly bool $includeInternal = false,
        private readonly ?Lead $currentLead = null,
    ) {
    }

    /**
     * @return list<Message>
     */
    #[Override]
    public function loadActive(string $threadId): array
    {
        $rawRows = AppModuleMessage::query()
            ->forEntity($this->entity)
            ->where('apps_id', $this->app->getId())
            ->whereHas('message', fn ($q) => $q->where('is_deleted', 0))
            ->with(['message.messageType', 'message.channels'])
            ->orderBy('message_id', 'asc')
            ->get();

        $customerFacingAgentIds = $this->includeInternal ? [] : $this->customerFacingAgentIds($rawRows);
        $rows = $rawRows
            ->filter(fn (AppModuleMessage $row): bool => $this->isInScope($row, $customerFacingAgentIds))
            ->values();

        // From the rows that stay: a second lead that only has rows left out is nothing to tell apart.
        $leadTitleByMessage = $this->buildLeadTitleByMessage(
            $rows->pluck('message_id')->filter()->unique()->all(),
        );

        $identity = $this->entityIdentityLabel();

        return $rows
            ->map(function (AppModuleMessage $appModuleMessage) use ($leadTitleByMessage, $identity): ?Message {
                $socialMessage = $appModuleMessage->message;
                $stored = $socialMessage->getMessage();
                $text = (string) ($stored['content'] ?? $stored['text'] ?? '');

                $fromIa = (bool) ($stored['from_ia'] ?? false);
                $fromHuman = (bool) ($stored['from_human'] ?? false);

                // Inbound attachments live in the message JSON (userChat) or as attached files
                // (channel). Surface them as a text marker so an attachment-only turn survives and
                // the agent "remembers" what was sent on later, text-only history rebuilds.
                $marker = $fromIa ? '' : $this->buildAttachmentMarker($stored, $text, $socialMessage);

                if ($text === '' && $marker === '') {
                    return null;
                }

                $leadPrefix = LeadLabel::for($leadTitleByMessage[$socialMessage->getId()] ?? '');

                if ($fromIa) {
                    $clean = self::withoutHistoryMarks($text);

                    if (trim($clean) === '') {
                        return null;
                    }

                    // A model writes its next reply in the shape of its past ones, so a customer-facing
                    // agent's own turns carry no label. An internal agent's keep it: its replies about a
                    // person with several deals need telling apart.
                    $ownLabel = $this->includeInternal ? $leadPrefix : '';

                    return new AssistantMessage($ownLabel . $clean)
                        ->setId('social:' . $socialMessage->getId());
                }

                $text = self::withMarker($text, $marker);
                $channel = $socialMessage->channels->first();

                if ($channel?->isInternalChannel()) {
                    $prefixed = "[INTERNAL - {$channel->name}] {$text}";
                } elseif ($fromHuman) {
                    $owner = $socialMessage->user?->displayname ?: 'Owner';
                    $prefixed = "[Owner - {$owner}] {$text}";
                } else {
                    $prefixed = "[{$identity}] {$text}";
                }

                return new UserMessage($leadPrefix . $prefixed)->setId('social:' . $socialMessage->getId());
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * The prompt is filed by the path's own writer: after the turn on userChat, never for a wake.
     */
    #[Override]
    public function holdsTurnPrompt(): bool
    {
        return false;
    }

    /**
     * Persists ONLY tool-call / tool-result telemetry. The conversational rows (user prompt + assistant
     * reply) are written, and attached to this same Lead/People entity, by the canonical writer of every
     * path that uses this store: connector createMessage(), PersistChatTurnToSocialAction (userChat),
     * FollowUp persistMessage(), and the outreach action. A second copy would reach the model twice (see
     * KanvasHistoryTrimmer); tool telemetry is the only thing no other writer captures.
     */
    #[Override]
    protected function persist(string $threadId, Message $message): void
    {
        if (! self::isConversationTurn($message)) {
            return;
        }

        $isToolCall = $message instanceof ToolCallMessage;
        $isToolResult = $message instanceof ToolResultMessage;

        if (! $isToolCall && ! $isToolResult) {
            return;
        }

        $isAssistant = $message->getRole() === MessageRole::ASSISTANT->value;
        $verb = $isAssistant ? self::AGENT_VERB : self::USER_VERB;
        $messageType = MessageTypeService::getOrCreate($this->app, $verb);

        $messageData = [
            'content' => (string) ($message->getContent() ?? ''),
            'from_me' => $isAssistant,
            'from_ia' => $isAssistant,
            'from_human' => ! $isAssistant,
            'thread_id' => $this->sessionThreadId ?? $threadId,
        ];

        $calls = self::serializeCalls($message->getToolCalls());

        if ($isToolCall) {
            $messageData['tool_calls'] = $calls;
        }

        if ($isToolResult) {
            $messageData['tool_results'] = $calls;
        }

        $usage = ConversationUsageSqlHelper::neuronUsageRow($message);

        if ($usage !== []) {
            $messageData['usage'] = $usage;
        }

        $createMessageAction = new CreateMessageAction(
            new MessageInput(
                app: $this->app,
                company: $this->company,
                user: $this->user,
                type: $messageType,
                message: $messageData,
                is_public: 0,
            )
        );
        $createMessageAction->runWorkflow = false;
        $socialMessage = $createMessageAction->execute();
        $socialMessage->addEntity($this->entity);

        $people = $this->resolvePeopleForDualWrite();
        if ($people !== null) {
            new PeopleChannelService()->attachMessageToPeopleChannel(
                $socialMessage,
                $people,
                $this->app,
                $this->company,
                $this->user,
            );
        }

        $lead = $this->resolveLeadForDualWrite();
        if ($lead !== null) {
            new LeadChannelService()->attachMessageToLeadChannel(
                $socialMessage,
                $lead,
                $this->app,
                $this->company,
                $this->user,
            );
        }
    }

    private function entityIdentityLabel(): string
    {
        if (method_exists($this->entity, 'people') && $this->entity->people) {
            $name = (string) $this->entity->people->getName();
            if ($name !== '') {
                return "Lead - {$name}";
            }
        }

        if ($this->entity instanceof People) {
            $name = (string) $this->entity->getName();
            if ($name !== '') {
                return "Prospect - {$name}";
            }
        }

        return class_basename($this->entity) . ':' . $this->entity->getKey();
    }

    /**
     * @param list<int> $customerFacingAgentIds
     */
    private function isInScope(AppModuleMessage $row, array $customerFacingAgentIds): bool
    {
        $message = $row->message;

        if (! $message) {
            return false;
        }

        $stored = $message->getMessage();

        // PersistChatTurnToSocialAction writes the session UUID under `session_id`; persist()
        // writes it under `thread_id`. Both refer to the same value — accept either so
        // promoted-session history loads the full pre-promote conversation.
        $messageThreadId = $stored['thread_id'] ?? $stored['session_id'] ?? null;
        if ($this->sessionThreadId !== null && $messageThreadId !== $this->sessionThreadId) {
            return false;
        }

        return $this->includeInternal || ! $this->isStaffSide(
            $message,
            $message->messageType?->verb ?? self::USER_VERB,
            $stored,
            $customerFacingAgentIds
        );
    }

    /**
     * A customer-facing history is the conversation with the customer and nothing else. The verb alone
     * cannot tell: an AI Assist answer and a teammate's chat with another agent are linked to the same
     * record, and would read back as this agent's own replies. A chat row that names no agent stays:
     * rows older than the payload carry none.
     *
     * @param array<string, mixed> $stored
     * @param list<int> $customerFacingAgentIds
     */
    private function isStaffSide(
        SocialMessage $message,
        string $verb,
        array $stored,
        array $customerFacingAgentIds
    ): bool {
        if (in_array($verb, self::INTERNAL_VERBS, true)) {
            return true;
        }

        if ($message->channels->contains(fn (Channel $channel): bool => $channel->isInternalChannel())) {
            return true;
        }

        return $verb === AgentMessageTypeEnum::CHAT->value
            && isset($stored['agent_id'])
            && ! in_array((int) $stored['agent_id'], $customerFacingAgentIds, true);
    }

    /**
     * The agents whose in-app chats are a customer's own conversation (a shopping assistant, a public
     * demo). Deleted agents and deleted types included: their past chats did not change audience.
     *
     * @param Collection<int, AppModuleMessage> $rows
     * @return list<int>
     */
    private function customerFacingAgentIds(Collection $rows): array
    {
        $chat = AgentMessageTypeEnum::CHAT->value;
        $agentIds = $rows
            ->filter(fn (AppModuleMessage $row): bool => $row->message?->messageType?->verb === $chat)
            ->map(fn (AppModuleMessage $row): int => (int) ($row->message->getMessage()['agent_id'] ?? 0))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($agentIds === []) {
            return [];
        }

        return Agent::withTrashed()
            ->fromApp($this->app)
            ->whereIn('id', $agentIds)
            ->with(['type' => fn ($type) => $type->withTrashed()])
            ->get()
            ->filter(fn (Agent $agent): bool => $agent->conversesWithCustomer())
            ->modelKeys();
    }

    /**
     * A reply stored with a label the model copied would otherwise come back as its own words.
     */
    private static function withoutHistoryMarks(string $text): string
    {
        $text = LeadLabel::strip($text);

        return LeadLabel::strip(preg_replace('/^(\[Assistant\]\s*)+/', '', $text) ?? $text);
    }

    /**
     * Bulk-fetch the Lead title for each message_id so a People-scoped history can prefix a turn with
     * [Lead: <title>] and the LLM can separate cross-deal threads. No-op on Lead-scoped sessions, and
     * when every message is about the same lead: there is nothing to tell apart.
     *
     * @param list<int> $messageIds
     * @return array<int, string> message_id => lead title
     */
    private function buildLeadTitleByMessage(array $messageIds): array
    {
        if ($messageIds === [] || ! ($this->entity instanceof People)) {
            return [];
        }

        $messageToLeadId = AppModuleMessage::query()
            ->whereIn('message_id', $messageIds)
            ->where('system_modules', Lead::class)
            ->pluck('entity_id', 'message_id')
            ->all();

        if (count(array_unique($messageToLeadId)) < 2) {
            return [];
        }

        $leadTitles = Lead::query()
            ->whereIn('id', array_unique(array_values($messageToLeadId)))
            ->pluck('title', 'id')
            ->all();

        $out = [];
        foreach ($messageToLeadId as $messageId => $leadId) {
            if (isset($leadTitles[$leadId])) {
                $out[(int) $messageId] = (string) $leadTitles[$leadId];
            }
        }

        return $out;
    }

    /**
     * Prefers the descriptions backfilled by DescribeMessageAttachmentsJob (`attachment_descriptions`);
     * falls back to the raw `images` URL list (userChat) and, only when the turn would otherwise vanish,
     * the attached files (channel inbound) — the file lookup is gated to avoid an N+1 across the whole
     * history. Probe via the `files` relation, not `getFiles()`: the latter hands back
     * FilesystemEntities rows, which `isDescribableFile()` rejects with a TypeError.
     */
    private function buildAttachmentMarker(array $stored, string $text, SocialMessage $socialMessage): string
    {
        $descriptions = array_values(array_filter(
            (array) ($stored['attachment_descriptions'] ?? []),
            static fn (mixed $d): bool => is_string($d) && trim($d) !== '',
        ));

        if ($descriptions !== []) {
            return implode(' ', array_map(self::marker(...), $descriptions));
        }

        $images = (array) ($stored['images'] ?? []);

        if ($images !== []) {
            return implode(' ', array_fill(0, count($images), self::marker(null)));
        }

        if ($text === '' && $socialMessage->files->contains(
            fn (Filesystem $file): bool => AttachmentDescriptionService::isDescribableFile($file)
        )) {
            return self::marker(null);
        }

        return '';
    }

    private function resolveLeadForDualWrite(): ?Lead
    {
        if ($this->entity instanceof Lead) {
            return $this->entity;
        }

        return $this->currentLead;
    }

    private function resolvePeopleForDualWrite(): ?People
    {
        if ($this->entity instanceof People) {
            return $this->entity;
        }

        if ($this->entity instanceof Lead) {
            return $this->entity->people;
        }

        return null;
    }
}
