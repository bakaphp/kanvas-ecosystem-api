<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Services;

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
            ],
            'conversation' => array_map(self::message(...), $messages),
            'events' => self::events($lead, $event),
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
