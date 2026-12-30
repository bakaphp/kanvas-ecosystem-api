<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Stores;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Guild\Leads\Services\LeadChannelService;
use Kanvas\Intelligence\Agents\ChatHistory\LeadLabel;
use Kanvas\Intelligence\Agents\ChatHistory\SentAt;
use Kanvas\Intelligence\Agents\Enums\AgentMessageTypeEnum;
use Kanvas\Intelligence\Agents\Helpers\ConversationUsageSqlHelper;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Repositories\AgentsRepository;
use Kanvas\Intelligence\Agents\Services\ArtifactBlockService;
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
        LeadMessageTypeEnum::LEAD_EVENT->value,
    ];

    public function __construct(
        private readonly Apps $app,
        private readonly Companies $company,
        private readonly Users $user,
        private readonly Model $entity,
        private readonly ?string $sessionThreadId = null,
        private readonly bool $includeInternal = false,
        private readonly ?Lead $currentLead = null,
        private readonly ?Agent $reader = null,
        private readonly bool $namesEveryAgent = false,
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
        $rows->loadMissing('message.files');

        // From the rows that stay: a second lead that only has rows left out is nothing to tell apart.
        $leadLabelByMessage = $this->leadLabelByMessage(
            $rows->pluck('message_id')->filter()->unique()->all(),
        );

        $speakers = $this->speakers($rows);
        $identity = $this->entityIdentityLabel();
        $timezone = $this->company->getTimezone();

        return $rows
            ->map(function (AppModuleMessage $appModuleMessage) use (
                $leadLabelByMessage,
                $speakers,
                $identity,
                $timezone
            ): ?Message {
                $socialMessage = $appModuleMessage->message;
                $stored = $socialMessage->getMessage();
                $text = (string) ($stored['content'] ?? $stored['text'] ?? '');

                $fromIa = (bool) ($stored['from_ia'] ?? false);
                $fromHuman = (bool) ($stored['from_human'] ?? false);

                // Inbound attachments live in the message JSON (userChat) or as attached files
                // (channel). Surface them as a text marker so an attachment-only turn survives and
                // the agent "remembers" what was sent on later, text-only history rebuilds.
                $marker = $fromIa ? '' : $this->buildAttachmentMarker($stored, $socialMessage);

                if ($text === '' && $marker === '') {
                    return null;
                }

                $leadPrefix = $leadLabelByMessage[$socialMessage->getId()] ?? '';

                if ($fromIa) {
                    $clean = self::withoutHistoryMarks($text);

                    if (trim($clean) === '') {
                        return null;
                    }

                    $artifacts = is_array($stored['artifacts'] ?? null) ? $stored['artifacts'] : [];
                    $said = new ArtifactBlockService()->withMarkers($clean, $artifacts);
                    $speaker = $speakers->get((int) ($stored['agent_id'] ?? 0));

                    if ($speaker !== null && $this->isAnotherAgent($speaker)) {
                        $label = SentAt::append(
                            'Another agent - ' . $speaker->spokenName(),
                            SentAt::of($socialMessage->created_at, $timezone)
                        );

                        return new UserMessage("{$leadPrefix}[{$label}] {$said}")
                            ->setId('social:' . $socialMessage->getId());
                    }

                    if ($this->namesEveryAgent) {
                        // Never the internal name: a customer-facing agent reads these lines too.
                        $said = '[' . (Str::trimToNull($speaker?->public_name) ?? 'Agent') . "] {$said}";
                    }

                    // A model writes its next reply in the shape of its past ones, so a customer-facing
                    // agent's own turns carry no label. An internal agent's keep it: its replies about a
                    // person with several deals need telling apart.
                    $ownLabel = $this->includeInternal ? $leadPrefix : '';

                    return new AssistantMessage($ownLabel . $said)
                        ->setId('social:' . $socialMessage->getId());
                }

                $text = self::withMarker($text, $marker);
                $channel = $socialMessage->channels->first();

                if ($channel?->isInternalChannel()) {
                    $author = "INTERNAL - {$channel->name}";
                } elseif ($fromHuman) {
                    $author = 'Owner - ' . ($socialMessage->user?->displayname ?: 'Owner');
                } else {
                    $author = $identity;
                }

                $label = SentAt::append($author, SentAt::of($socialMessage->created_at, $timezone));

                return new UserMessage("{$leadPrefix}[{$label}] {$text}")
                    ->setId('social:' . $socialMessage->getId());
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

    /**
     * @param Collection<int, AppModuleMessage> $rows
     * @return Collection<int, Agent>
     */
    private function speakers(Collection $rows): Collection
    {
        if ($this->reader === null && ! $this->namesEveryAgent) {
            return new Collection();
        }

        return AgentsRepository::getSpeakers(
            $this->app,
            $this->company,
            $rows->map(fn (AppModuleMessage $row): mixed => $row->message->getMessage()['agent_id'] ?? null)->all()
        );
    }

    /**
     * What another agent told this contact reads as this agent's own words unless it is kept apart, the
     * way a salesperson's turns are. Only an agent with a public name of its own is another one to the
     * contact: the follow-up and outreach agents carry none and write as the persona the contact knows.
     */
    private function isAnotherAgent(Agent $speaker): bool
    {
        return $this->reader !== null
            && $speaker->getId() !== $this->reader->getId()
            && Str::trimToNull($speaker->public_name) !== null
            && $speaker->spokenName() !== $this->reader->spokenName();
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
     * demo).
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

        return AgentsRepository::getCustomerFacingIds($this->app, among: $agentIds);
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
     * The label that says which of the person's leads a message is on. For a person on staff it is
     * the lead's title, and only when the messages span several. A customer-facing agent with a lead
     * in scope reads every other lead as earlier or later, with its status: a person who said no on a
     * lead and opened another a month later is not saying no to the new one, and the old conversation
     * is all there is to read when the new lead's first message is being written.
     *
     * @param list<int> $messageIds
     *
     * @return array<int, string> message id → label
     */
    private function leadLabelByMessage(array $messageIds): array
    {
        if ($messageIds === [] || ! ($this->entity instanceof People)) {
            return [];
        }

        $messageToLeadId = AppModuleMessage::query()
            ->whereIn('message_id', $messageIds)
            ->where('system_modules', Lead::class)
            ->pluck('entity_id', 'message_id')
            ->all();

        $leadIds = array_values(array_unique(array_map('intval', $messageToLeadId)));

        // Only a customer-facing agent is told which lead is the one it is on: it always works one
        // person and the lead they just opened, and it is the one that takes an old answer for a new
        // one. A person on staff asking about a customer reads all their leads as equals.
        $inScope = $this->includeInternal ? null : $this->currentLead;
        $otherLeads = $inScope === null ? [] : array_diff($leadIds, [(int) $inScope->getId()]);

        // Nothing to tell apart: every message is on one lead, and it is the one in scope when one is.
        if (count($leadIds) < 2 && $otherLeads === []) {
            return [];
        }

        $leads = Lead::query()
            ->whereIn('id', $leadIds)
            ->get(['id', 'title', 'leads_status_id'])
            ->keyBy(fn (Lead $lead): int => (int) $lead->getId());

        // The relation is not readable as a property: `status` is also a column of the lead.
        $statusNames = $inScope === null
            ? []
            : LeadStatus::query()
                ->whereIn('id', $leads->pluck('leads_status_id')->unique())
                ->pluck('name', 'id')
                ->all();

        $labelByLead = $leads->map(fn (Lead $lead): string => LeadLabel::for(
            (string) $lead->title,
            self::whichLead($lead, $inScope, $statusNames[$lead->leads_status_id] ?? null)
        ));

        return array_filter(array_map(
            fn (mixed $leadId): string => $labelByLead->get((int) $leadId, ''),
            $messageToLeadId
        ));
    }

    private static function whichLead(Lead $lead, ?Lead $inScope, ?string $status): string
    {
        if ($inScope === null) {
            return '';
        }

        if ($lead->is($inScope)) {
            return 'this lead';
        }

        return implode(', ', array_filter([
            ($lead->getId() < $inScope->getId() ? 'earlier' : 'later') . ' lead #' . $lead->getId(),
            $status,
        ]));
    }

    /**
     * One marker per file: its description (`attachment_descriptions`, written when the file is saved)
     * or a bare one while it has none, so a file is never silently missing from a turn that also has
     * text. A userChat turn lists its pictures as `images` too; the larger count wins. Read the `files`
     * relation, not `getFiles()`: that one returns FilesystemEntities rows, which `isDescribableFile()`
     * rejects with a TypeError.
     */
    private function buildAttachmentMarker(array $stored, SocialMessage $socialMessage): string
    {
        $descriptions = array_values(array_filter(
            (array) ($stored['attachment_descriptions'] ?? []),
            static fn (mixed $d): bool => is_string($d) && trim($d) !== '',
        ));

        $files = $socialMessage->files
            ->filter(fn (Filesystem $file): bool => AttachmentDescriptionService::isDescribableFile($file))
            ->count();
        $undescribed = max($files, count((array) ($stored['images'] ?? []))) - count($descriptions);

        return implode(' ', [
            ...array_map(self::marker(...), $descriptions),
            ...array_fill(0, max(0, $undescribed), self::marker(null)),
        ]);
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
