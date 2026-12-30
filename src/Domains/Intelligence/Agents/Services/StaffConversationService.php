<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Services;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Kanvas\Intelligence\Agents\ChatHistory\SentAt;
use Kanvas\Intelligence\Agents\Helpers\ChatHelper;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentConversation;
use Kanvas\Intelligence\Agents\Models\AgentConversationMessage;
use Kanvas\Intelligence\Services\KanvasConversationStore;
use Kanvas\Intelligence\Sessions\Actions\CreateUserSessionAction;
use Kanvas\Intelligence\Sessions\Services\UserAgentChannelService;
use Kanvas\Users\Models\Users;
use NeuronAI\Chat\Enums\MessageRole;

/**
 * One staff member's own conversation with one agent, so a call and the console chat are the same
 * conversation. Only for a caller VoiceCallerLookupService::staffCaller() named. Never a contact's
 * history: a chat about a customer is the staff member's, and stays here.
 */
class StaffConversationService
{
    /** On the row of a call: the runtime may send the same call twice. */
    private const string CALL_SID = 'voice_call_sid';

    public function __construct(
        private readonly Agent $agent,
        private readonly Users $staff,
    ) {
    }

    /**
     * The latest turns, oldest first, each saying who and when.
     *
     * @return list<string>
     */
    public function recentLines(int $limit): array
    {
        $timezone = $this->agent->company->getTimezone();
        $name = Str::trimToNull($this->staff->firstname) ?? (string) $this->staff->displayname;

        return AgentConversationMessage::query()
            ->whereIn('conversation_id', $this->conversations()->select('id'))
            ->withInternal(false)
            ->where('is_public', 1)
            ->where('status', AgentConversationMessage::STATUS_COMPLETED)
            ->where('content', '!=', '')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'role', 'content', 'created_at'])
            ->reverse()
            ->map(function (AgentConversationMessage $message) use ($timezone, $name): string {
                $fromAgent = $message->role === MessageRole::ASSISTANT->value;
                $label = SentAt::append(
                    $fromAgent ? 'You' : $name,
                    SentAt::of($message->created_at, $timezone)
                );
                $text = $fromAgent
                    ? ChatHelper::extractTextFromResponse((string) $message->content)
                    : (string) $message->content;

                return "[{$label}] {$text}";
            })
            ->values()
            ->all();
    }

    /**
     * @return bool false when this call is already in one of their conversations
     */
    public function recordCall(string $callSid, string $notes): bool
    {
        $recorded = AgentConversationMessage::query()
            ->whereIn('conversation_id', $this->conversations()->select('id'))
            ->where('meta', 'like', '%' . json_encode($callSid) . '%')
            ->exists();

        if ($recorded) {
            return false;
        }

        new KanvasConversationStore()->logTurn(
            userId: $this->staff->getId(),
            sessionId: $this->sessionUuid(),
            agentClass: $this->agent->type?->handler ?? Agent::class,
            userMessage: 'I called you on the phone.',
            assistantResponse: $notes,
            agentId: $this->agent->getId(),
            participant: $this->staff,
            meta: [self::CALL_SID => $callSid],
        );

        return true;
    }

    /**
     * Whatever the chat was opened on: one started from a lead is still theirs.
     *
     * @return Builder<AgentConversation>
     */
    private function conversations(): Builder
    {
        [$participantType, $participantId] = KanvasConversationStore::participantColumns($this->staff, null);

        // Ids, not models: an id is never widened by the runtime's app key.
        return AgentConversation::query()
            ->fromApp($this->agent->app->getId())
            ->fromCompany($this->agent->company->getId())
            ->where('agent_id', $this->agent->getId())
            ->where('participant_type', $participantType)
            ->where('participant_id', $participantId);
    }

    /**
     * The session the console opens: the one durable thread of an internal agent, or else the staff
     * member's latest chat with it. A conversation's title is its session's uuid.
     */
    private function sessionUuid(): string
    {
        if ($this->agent->conversesWithUser()) {
            return new UserAgentChannelService()->resolveSession(
                human: $this->staff,
                agent: $this->agent,
                app: $this->agent->app,
                company: $this->agent->company,
                entity: $this->staff,
            )->uuid;
        }

        $latest = $this->conversations()
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->value('title');

        return $latest ?? new CreateUserSessionAction(
            agent: $this->agent,
            user: $this->staff,
            app: $this->agent->app,
            company: $this->agent->company,
        )->execute()->uuid;
    }
}
