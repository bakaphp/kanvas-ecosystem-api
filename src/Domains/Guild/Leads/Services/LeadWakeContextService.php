<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Services;

use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Summary\LeadConversationMessages;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\Social\Messages\Models\AppModuleMessage;
use Kanvas\Social\Messages\Models\Message;

/**
 * What an agent woken by a ledger event reads about a lead: the event that woke it, the end of the
 * conversation (staff notes included, marked as such) and what the ledger says happened to the lead.
 */
final class LeadWakeContextService
{
    private const int MESSAGES = 60;
    private const int MESSAGE_CHARS = 1500;
    /** More rows than messages kept: summaries, tool calls and emptied rows are not conversation. */
    private const int ROWS_SCANNED = 180;
    private const int EVENTS = 40;

    /** What a ledger row adds beyond its type, when it has it. */
    private const array EVENT_FACTS = [
        'reason',
        'channel',
        'channels',
        'handoff_type',
        'from',
        'to',
        'resolution_timing',
        'late_by_minutes',
        'overdue_minutes',
        'need',
        'urgency',
        'due_at',
        'notified',
        'resend',
        'summary',
        'error_code',
        'message_sent',
        'follow_up_count',
        'sender_type',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function for(Lead $lead, Event $event): array
    {
        $messages = self::latestMessages($lead);

        return [
            'trigger' => [
                'event' => $event->event_type,
                'at' => $event->occurred_at->toIso8601String(),
                'message_id' => self::messageRef($event->payload['message_id'] ?? null),
                ...self::facts($event),
            ],
            'as_of' => now()->toIso8601String(),
            'lead' => [
                'already_handed_off' => (bool) $lead->get(ConfigurationEnum::AGENT_HAND_OFF->value),
                'handoff' => self::handoff($lead, $event),
            ],
            'conversation' => array_map(self::message(...), $messages),
            'events' => self::events($lead, $event),
        ];
    }

    /**
     * The handoff the event is about, else the one still waiting on a person: what it is about, where
     * it stands and how long the person has. Whether its need was met is the reader's prompt to
     * decide, from the conversation and the notes that follow.
     *
     * @return array<string, mixed>|null
     */
    private static function handoff(Lead $lead, Event $event): ?array
    {
        $handoffId = (int) ($event->payload['handoff_id'] ?? 0);
        $handoff = $handoffId > 0
            ? $lead->handoffs()->where('is_deleted', 0)->find($handoffId)
            : Handoff::openFor($lead);

        if ($handoff === null) {
            return null;
        }

        return [
            'id' => $handoff->getKey(),
            'opened_at' => $handoff->created_at?->toIso8601String(),
            'open' => $handoff->isOpen(),
            'stage' => $handoff->stage->kind->value,
            'need' => $handoff->need,
            'urgency' => $handoff->urgency->value,
            'due_at' => $handoff->due_at?->toIso8601String(),
            'overdue' => $handoff->isOverdue(),
            'summary' => $handoff->summary,
        ];
    }

    /**
     * The end of the conversation, oldest first. The reader starts from an id and goes forward, so
     * it is started near the end: read from the beginning, a long conversation would fill the
     * budget with its first messages and leave out the one the agent was woken about.
     *
     * @return list<Message>
     */
    private static function latestMessages(Lead $lead): array
    {
        $windowStart = AppModuleMessage::query()
            ->forEntity($lead)
            ->where('apps_id', $lead->apps_id)
            ->orderByDesc('message_id')
            ->limit(self::ROWS_SCANNED)
            ->pluck('message_id')
            ->min();

        return array_slice(
            LeadConversationMessages::after($lead, max(0, (int) $windowStart - 1), PHP_INT_MAX),
            -self::MESSAGES
        );
    }

    /**
     * @return array{id: string, at: string|null, actor: string, channel: string|null, text: string}
     */
    private static function message(Message $message): array
    {
        $payload = $message->getMessage();

        return [
            'id' => (string) self::messageRef($message->getId()),
            'at' => $message->created_at?->toIso8601String(),
            'actor' => self::actor($message),
            'channel' => $payload['communication']['channel'] ?? $message->messageType?->verb,
            'text' => mb_substr($message->contentText(), 0, self::MESSAGE_CHARS),
        ];
    }

    private static function actor(Message $message): string
    {
        $speaker = LeadConversationMessages::speaker($message);

        return match (true) {
            $speaker === 'Customer' => 'customer',
            $speaker === 'Agent' => 'agent',
            str_starts_with($speaker, 'Salesperson') => 'seller',
            default => 'staff_note',
        };
    }

    /**
     * The lead's own ledger, oldest first. Messages are left out: the conversation carries them.
     *
     * @return list<array<string, mixed>>
     */
    private static function events(Lead $lead, Event $trigger): array
    {
        return Event::query()
            ->where('apps_id', $lead->apps_id)
            ->where('companies_id', $lead->companies_id)
            ->where('source_entity_type', Lead::class)
            ->where('source_entity_id', $lead->getKey())
            ->where('event_type', 'like', 'lead.%')
            ->whereNotIn('event_type', [LeadMessageLedgerService::RECEIVED, LeadMessageLedgerService::SENT])
            ->where('id', '!=', $trigger->id)
            ->orderByDesc('id')
            ->limit(self::EVENTS)
            ->get()
            ->reverse()
            ->map(static fn (Event $event): array => [
                'type' => $event->event_type,
                'at' => $event->occurred_at->toIso8601String(),
                'message_id' => self::messageRef($event->payload['message_id'] ?? null),
                ...self::facts($event),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private static function facts(Event $event): array
    {
        return array_filter(
            array_intersect_key($event->payload ?? [], array_flip(self::EVENT_FACTS)),
            static fn (mixed $value): bool => $value !== null && $value !== ''
        );
    }

    /** The same reference a message has in `conversation`, so an answer can point at it. */
    private static function messageRef(mixed $messageId): ?string
    {
        return $messageId !== null ? 'm' . $messageId : null;
    }
}
