<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Stores;

use Baka\Traits\ScalarCoercionTrait;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\ChatHistory\KanvasHistoryTrimmer;
use Kanvas\Intelligence\Agents\ChatHistory\SentAt;
use Kanvas\Intelligence\Agents\Enums\CaptionTargetEnum;
use Kanvas\Intelligence\Agents\Enums\ConversationMessageKindEnum;
use Kanvas\Intelligence\Agents\Helpers\ConversationStepsHelper;
use Kanvas\Intelligence\Agents\Helpers\ConversationUsageSqlHelper;
use Kanvas\Intelligence\Agents\Jobs\DescribeMessageAttachmentsJob;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentConversationMessage;
use Kanvas\Intelligence\Agents\Neuron\Middleware\ReadsThreadInboxMiddleware;
use Kanvas\Intelligence\Services\KanvasConversationStore;
use Kanvas\Users\Models\Users;
use NeuronAI\Chat\Enums\MessageRole;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Tools\ToolCall;
use Override;

/**
 * The agent's own transcript: one row per turn in `agent_conversation_messages`, keyed to one
 * conversation per session and agent.
 */
class ConversationMessageStore extends KanvasMessageStore
{
    use ScalarCoercionTrait;

    private const string CONNECTION = 'intelligence';
    private const string TABLE_CONVERSATIONS = 'agent_conversations';
    private const string TABLE_MESSAGES = 'agent_conversation_messages';
    private const string MODEL_CONTENT = 'model_content';

    /**
     * A memory backstop, not a context limit: the trimmer cuts to the token window, and this only
     * bounds how many longtext rows are hydrated to get there. Deliberately far above what any window
     * can hold, so the token trim is always what decides — a row cap that bound first would silently
     * shorten memory on a wide model.
     */
    private const int MAX_LOADED_ROWS = 1_000;

    /** @var array<string, string> thread id => conversation id */
    private array $conversations = [];

    private ?KanvasConversationStore $conversationStore = null;

    /**
     * @param string|null $sessionId Keys the conversation when set (one thread per session and agent);
     *                               the thread id is the key otherwise. userChat binds the session uuid
     *                               as the thread, so the two agree there; a channel turn is bound to the
     *                               entity uuid and keeps its session-keyed conversation through this.
     * @param list<string> $turnMedia Current turn's attachment URLs (image/audio/PDF), captured on the
     *                                user message so a later text-only rebuild still remembers them.
     */
    public function __construct(
        private readonly Apps $app,
        private readonly Companies $company,
        private readonly Users $user,
        private readonly string $agentClass,
        private readonly ?string $sessionId = null,
        private readonly ?Agent $agent = null,
        private readonly array $turnMedia = [],
        private readonly ?string $model = null,
        private readonly bool $privateUserTurn = false,
        private readonly ?Model $participant = null,
    ) {
    }

    /**
     * A question as this store sends, stores and replays it: dated when sent, the row kept bare with
     * that instant as its `created_at`, and replayed dated from it. A question sent bare would differ
     * from its replay, and Claude's cached prefix ends right after the question, so every turn would
     * pay for its whole history: a turn reaches chat() through here.
     */
    public static function datedTurn(
        string $text,
        ?string $timezone,
        ?DateTimeInterface $sentAt = null
    ): UserMessage {
        $sentAt = Carbon::instance($sentAt ?? now());
        $message = new UserMessage(SentAt::prefix($text, SentAt::of($sentAt, $timezone)));
        $message->addMetadata(SentAt::METADATA, $sentAt->toIso8601String());

        return $message;
    }

    public function conversationId(string $threadId): string
    {
        return $this->conversations[$threadId] ??= $this->conversationStore()->conversationForSession(
            $this->user->getId(),
            $this->sessionId ?? $threadId,
            $this->agent?->getId(),
            $this->app->getId(),
            $this->company->getId(),
            $this->participant,
        );
    }

    /**
     * Text-only on purpose: steps and usage are longtext on every row and the model never sees them.
     * `meta` is read for its `__meta` flags (the summary row's), which the trimmer needs on a reload.
     *
     * @return list<Message>
     */
    #[Override]
    public function loadActive(string $threadId): array
    {
        $rows = $this->activeRows($threadId)
            ->orderByDesc('sequence')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MAX_LOADED_ROWS)
            ->get(['id', 'role', 'kind', 'content', 'attachments', 'meta', 'created_at'])
            ->reverse()
            ->values();

        $interrupted = $this->resumesInterruptedTurn ? $this->interruptedToolRounds($rows) : [];
        $timezone = $this->company->getTimezone();

        return $rows
            ->map(function (object $row) use ($interrupted, $timezone): ?Message {
                if (array_key_exists($row->id, $interrupted)) {
                    return $interrupted[$row->id];
                }

                $content = self::modelContent($row) ?? (string) ($row->content ?? '');
                $marker = self::attachmentMarker($this->decodeJsonArray($row->attachments ?? null) ?? []);

                if ($content === '' && $marker === '') {
                    return null;
                }

                $content = self::withMarker($content, $marker);

                if ($row->role === MessageRole::ASSISTANT->value) {
                    return self::asStoredRow(new AssistantMessage($content), $row);
                }

                // A user row with a kind is a tool result, not something a person wrote.
                $sentAt = $row->kind === null ? SentAt::of($row->created_at, $timezone) : '';

                return self::asStoredRow(new UserMessage(SentAt::prefix($content, $sentAt)), $row);
            })
            ->filter()
            ->values()
            ->all();
    }

    private static function modelContent(object $row): ?string
    {
        $content = self::meta($row)[self::MODEL_CONTENT] ?? null;

        return is_string($content) ? $content : null;
    }

    /**
     * Not decodeJsonArray(): that helper re-indexes to a list, and meta is keyed.
     *
     * @return array<string, mixed>
     */
    private static function meta(object $row): array
    {
        $meta = is_string($row->meta ?? null) ? json_decode($row->meta, true) : null;

        return is_array($meta) ? $meta : [];
    }

    private static function asStoredRow(Message $message, object $row): Message
    {
        foreach ((array) (self::meta($row)['__meta'] ?? []) as $key => $value) {
            $message->addMetadata((string) $key, $value);
        }

        return $message->setId((string) $row->id);
    }

    /**
     * The tool rounds a dead worker left at the end of the transcript, as the messages they were. Read
     * as text, a resumed turn ends on the call's lead-in, which Claude refuses as a prefill
     * (KANVAS-ECOSYSTEM-6QX), or shows the question alone and the tool runs twice. A call whose result
     * never landed maps to null: the resumed tool node writes that call itself.
     *
     * @param Collection<int, object> $rows oldest first
     * @return array<string, Message|null> by row id
     */
    private function interruptedToolRounds(Collection $rows): array
    {
        $toolKinds = [
            ConversationMessageKindEnum::TOOL_CALL->value,
            ConversationMessageKindEnum::TOOL_RESULT->value,
        ];
        $trailing = $rows
            ->reverse()
            ->takeWhile(static fn (object $row): bool => in_array($row->kind, $toolKinds, true))
            ->reverse()
            ->values();

        if ($trailing->isEmpty()) {
            return [];
        }

        $steps = DB::connection(self::CONNECTION)
            ->table(self::TABLE_MESSAGES)
            ->whereIn('id', $trailing->pluck('id')->all())
            ->pluck('steps', 'id');

        $rounds = [];

        foreach ($trailing as $row) {
            $answered = $row->kind === ConversationMessageKindEnum::TOOL_RESULT->value;
            $calls = self::toolCallsOf($this->decodeJsonArray($steps[$row->id] ?? null) ?? [], $answered);
            $content = (string) ($row->content ?? '');

            $message = $answered
                ? new ToolResultMessage($calls)
                : new ToolCallMessage($content === '' ? null : $content, $calls);

            // The metadata is part of the call: Gemini refuses a function call replayed without the
            // thought signature it came with.
            $rounds[$row->id] = self::asStoredRow($message, $row);
        }

        $last = $trailing->last();

        if ($last->kind === ConversationMessageKindEnum::TOOL_CALL->value) {
            $rounds[$last->id] = null;
        }

        return $rounds;
    }

    /**
     * @param array<int, mixed> $steps
     * @param bool $answered a result row: every call gets a result, because the row stores none for an
     *                       empty one and a provider mapper throws on a call that has none
     * @return list<ToolCall>
     */
    private static function toolCallsOf(array $steps, bool $answered): array
    {
        $calls = [];

        foreach ($steps as $step) {
            foreach ((array) ($step['tool_calls'] ?? []) as $stored) {
                $name = (string) ($stored['name'] ?? '');
                $callId = (string) ($stored['id'] ?? '');
                $call = new ToolCall($name, $callId, (array) ($stored['arguments'] ?? []));

                if ($answered) {
                    $call->setResult($stored['result'] ?? '');
                }

                $calls[] = $call;
            }
        }

        return $calls;
    }

    /**
     * @param list<string> $ids
     */
    #[Override]
    public function archiveMessages(string $threadId, array $ids): void
    {
        $this->activeRows($threadId)->whereIn('id', $ids)->update(['archived_at' => now()]);
    }

    #[Override]
    protected function archiveAll(string $threadId): void
    {
        $this->activeRows($threadId)->update(['archived_at' => now()]);
    }

    #[Override]
    protected function persist(string $threadId, Message $message): void
    {
        if (! self::isConversationTurn($message)) {
            return;
        }

        $messageId = self::rowUuid($message);
        $conversationId = $this->conversationId($threadId);

        if ($this->reviveArchivedRow($messageId, $conversationId)) {
            return;
        }

        $role = $message->getRole();
        $content = (string) ($message->getContent() ?? '');

        $sentAt = $message->getMetadata(SentAt::METADATA);
        $createdAt = now();

        // The row's time is the one the question was dated with, or its replay reads a minute off.
        if (is_string($sentAt)) {
            $createdAt = Carbon::parse($sentAt)->setTimezone(config('app.timezone'));
            $content = SentAt::unprefix($content);
        }

        $isToolCall = $message instanceof ToolCallMessage;
        $isToolResult = $message instanceof ToolResultMessage;

        if ($content === '' && ! $isToolCall && ! $isToolResult) {
            return;
        }

        DB::connection(self::CONNECTION)
            ->table(self::TABLE_CONVERSATIONS)
            ->where('id', $conversationId)
            ->update(['updated_at' => now()]);

        $toolCalls = $isToolCall ? self::serializeCalls($message->getToolCalls()) : [];
        $toolResults = $isToolResult ? self::serializeCalls($message->getToolCalls()) : [];

        $usage = ConversationUsageSqlHelper::neuronUsageRow($message);
        // Neuron does not put the model on the message; the spend rollup prices by it.
        if ($role === MessageRole::ASSISTANT->value && $this->model !== null && ! isset($usage['model'])) {
            $usage['model'] = $this->model;
        }

        // A private turn (an injected wake instruction) hides only the user side; the reply stays visible.
        $isUserTurn = $role === MessageRole::USER->value;
        $joined = ReadsThreadInboxMiddleware::joinedRunningTurn($message);
        $isPublic = $this->privateUserTurn && $isUserTurn && ! $joined ? 0 : 1;

        $meta = $message->jsonSerialize();
        unset(
            $meta['__id'],
            $meta['role'],
            $meta['content'],
            $meta['usage'],
            $meta['tools'],
            $meta['__meta'][KanvasHistoryTrimmer::FOLDED_IDS],
            $meta['__meta'][SentAt::METADATA],
            $meta['__meta'][ReadsThreadInboxMiddleware::JOINED_MEDIA],
        );
        $kind = ConversationMessageKindEnum::of($message);

        $turnMedia = match (true) {
            $joined => $message->getMetadata(ReadsThreadInboxMiddleware::JOINED_MEDIA),
            $isUserTurn => $this->turnMedia,
            default => [],
        };
        $attachments = array_map(
            static fn (string $url): array => ['url' => $url, 'caption' => ''],
            array_values($turnMedia),
        );

        [$participantType, $participantId] = KanvasConversationStore::participantColumns($this->participant, $this->user->getId());

        DB::connection(self::CONNECTION)->table(self::TABLE_MESSAGES)->insert([
            'id' => $messageId,
            'conversation_id' => $conversationId,
            'user_id' => $this->user->getId(),
            'participant_type' => $participantType,
            'participant_id' => $participantId,
            'agent' => $this->agentClass,
            'role' => $role,
            'kind' => $kind?->value,
            'is_public' => $isPublic,
            'content' => $content,
            'attachments' => json_encode($attachments),
            'steps' => json_encode(ConversationStepsHelper::forRow(
                $role,
                $content,
                $toolCalls,
                $toolResults,
            )),
            'status' => AgentConversationMessage::STATUS_COMPLETED,
            'sequence' => $this->conversationStore()->nextSequence($conversationId),
            'usage' => json_encode($usage),
            'meta' => json_encode($meta),
            'created_at' => $createdAt,
            'updated_at' => now(),
        ]);

        if ($turnMedia !== [] && $this->agent !== null) {
            DescribeMessageAttachmentsJob::dispatch(
                $this->app,
                $this->agent,
                $this->user,
                CaptionTargetEnum::CONVERSATION_MESSAGE,
                $messageId,
                array_values($turnMedia),
            );
        }
    }

    /**
     * The reply is stored as the model wrote it, before the turn's checks remove a card or add a warning; the
     * person is shown the checked text. Saved over the row, a reload shows what was shown live, and a card the
     * checks removed does not come back with it. The model keeps reading its own words (`model_content`): a
     * notice or warning replayed as its past reply is a shape it would copy into the next one.
     */
    public static function replaceReplyContent(Message $reply, string $content): void
    {
        self::assistantRow($reply)->update([
            'content' => $content,
            'steps' => json_encode(ConversationStepsHelper::forRow(MessageRole::ASSISTANT->value, $content, [], [])),
            'meta->' . self::MODEL_CONTENT => (string) $reply->getContent(),
            'updated_at' => now(),
        ]);
    }

    /**
     * A draft the turn's correction replaced was never shown, so it is kept private like the correction itself.
     * The model still reads both: the corrected reply only makes sense after them.
     */
    public static function hideReply(Message $reply): void
    {
        self::assistantRow($reply)->update(['is_public' => 0, 'updated_at' => now()]);
    }

    private static function assistantRow(Message $reply): Builder
    {
        return DB::connection(self::CONNECTION)
            ->table(self::TABLE_MESSAGES)
            ->where('id', self::bareId($reply->getId()))
            ->where('role', MessageRole::ASSISTANT->value);
    }

    /**
     * A message whose row exists is one a summary kept: the flush archived it and it comes back active,
     * at the end of the window. The same check keeps a replayed write from inserting a duplicate key.
     */
    private function reviveArchivedRow(string $messageId, string $conversationId): bool
    {
        $rows = DB::connection(self::CONNECTION)->table(self::TABLE_MESSAGES)->where('id', $messageId);

        if (! (clone $rows)->exists()) {
            return false;
        }

        $rows->update([
            'archived_at' => null,
            'sequence' => $this->conversationStore()->nextSequence($conversationId),
            'updated_at' => now(),
        ]);

        return true;
    }

    private function conversationStore(): KanvasConversationStore
    {
        return $this->conversationStore ??= new KanvasConversationStore();
    }

    #[Override]
    public function activeWindowStartedAt(string $threadId): ?int
    {
        $oldest = $this->activeRows($threadId)->min('created_at');

        return $oldest === null ? null : Carbon::parse((string) $oldest)->getTimestamp();
    }

    private function activeRows(string $threadId): Builder
    {
        return DB::connection(self::CONNECTION)
            ->table(self::TABLE_MESSAGES)
            ->where('conversation_id', $this->conversationId($threadId))
            ->whereNull('archived_at');
    }
}
