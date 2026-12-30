<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Services;

use Kanvas\Communication\Messages\DataTransferObject\Sender;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\NervousSystem\Ledger\Enums\EventStatusEnum;
use Kanvas\Social\Messages\Models\AppModuleMessage;
use Kanvas\Social\Messages\Models\Message;
use Throwable;

/**
 * A lead's conversation on the ledger: one event per message that came in, per message that left,
 * and per send that failed. Written once the message is linked to its lead, never on the message's
 * own `created`, where the links and tags are still missing.
 *
 * Best effort, like the daily totals: a ledger write that fails is reported and never undoes the
 * message or the delivery that caused it.
 */
final class LeadMessageLedgerService
{
    public const string RECEIVED = 'lead.message.received';
    public const string SENT = 'lead.message.sent';
    public const string DELIVERY_FAILED = 'lead.message.delivery_failed';

    /** Our side of the conversation, written outside Kanvas (the dealer's own phone or mailbox). */
    public const string SENDER_EXTERNAL = 'external';

    /**
     * @param bool $fromUs the provider reported a message our own side wrote outside Kanvas
     */
    public static function recordInbound(
        Lead $lead,
        Message $message,
        string $channel,
        string $provider,
        bool $fromUs = false,
        ?string $consentSignal = null,
    ): void {
        try {
            $payload = [
                'message_id' => $message->getId(),
                'channel' => $channel,
                'provider' => $provider,
                'people_id' => $lead->people_id,
            ];

            if ($fromUs) {
                $lead->emitLedgerEvent(self::SENT, payload: [...$payload, 'sender_type' => self::SENDER_EXTERNAL]);

                return;
            }

            $lead->emitLedgerEvent(
                self::RECEIVED,
                payload: [...$payload, 'consent_signal' => $consentSignal],
                actorType: 'People',
                actorId: (int) $lead->people_id,
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Called from the delivery's `updated` hook, the one place every send passes whoever filed its
     * message: the ledger, a lead send that links it afterwards, a provider's later report.
     *
     * A send is announced the first time the delivery both reached the provider and has its
     * message; a failure each time the status becomes failed (a retry that fails again is a new one).
     */
    public static function recordDeliveryUpdate(Delivery $delivery): void
    {
        try {
            $failed = $delivery->wasChanged('status') && $delivery->status === DeliveryStatusEnum::FAILED;
            $sent = ! $failed
                && self::isSentAndFiled($delivery->message_id, $delivery->status)
                && ! self::isSentAndFiled(
                    $delivery->getRawOriginal('message_id'),
                    DeliveryStatusEnum::tryFrom((string) $delivery->getRawOriginal('status')),
                );

            if (! $failed && ! $sent) {
                return;
            }

            // After the commit: an event about a row that was rolled back names nothing.
            $delivery->getConnection()->afterCommit(
                static fn () => self::emitForDelivery($delivery, $failed ? self::DELIVERY_FAILED : self::SENT)
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function isSentAndFiled(mixed $messageId, ?DeliveryStatusEnum $status): bool
    {
        return $messageId !== null && $status?->reachedTheProvider() === true;
    }

    private static function emitForDelivery(Delivery $delivery, string $eventType): void
    {
        try {
            $request = $delivery->request;

            // A colleague's notification is no part of a customer's conversation.
            if ($request === null || $request->isToAddress()) {
                return;
            }

            $lead = self::leadOf($delivery);

            if ($lead === null) {
                return;
            }

            $sender = Sender::fromArray($request->sender);
            $failed = $eventType === self::DELIVERY_FAILED;

            $lead->emitLedgerEvent(
                $eventType,
                $failed ? EventStatusEnum::ERROR : EventStatusEnum::INFO,
                array_filter([
                    'message_id' => $delivery->message_id,
                    'delivery_id' => $delivery->getId(),
                    'channel' => $delivery->channel->value,
                    'provider' => $delivery->provider,
                    'people_id' => $lead->people_id,
                    'sender_type' => $sender->type,
                    'sender_id' => $sender->id,
                    'by_agent_id' => $sender->isAgent() ? $sender->id : null,
                    'tag' => $request->tag,
                    'attempts' => $delivery->attempts,
                    'delivery_status' => $delivery->status->value,
                    'error_code' => $failed ? $delivery->error_code : null,
                    'error' => $failed ? mb_substr((string) $delivery->error, 0, 500) : null,
                ], static fn (mixed $value): bool => $value !== null && $value !== ''),
                actorType: match (true) {
                    $sender->isAgent() => 'Agent',
                    $sender->isUser() => 'User',
                    default => null,
                },
                actorId: $sender->isAgent() || $sender->isUser() ? $sender->id : null,
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The lead the request is reported under, else the one its message is filed on: a send that
     * named no lead is stamped with it only after the delivery got its message.
     */
    private static function leadOf(Delivery $delivery): ?Lead
    {
        $leadId = $delivery->request->leads_id;

        if ($leadId === null && $delivery->message_id !== null) {
            $leadId = Message::query()
                ->find($delivery->message_id)
                ?->appModuleMessages
                ->first(static fn (AppModuleMessage $link): bool => $link->hasEntityOfClass(Lead::class))
                ?->entity_id;
        }

        return $leadId !== null ? Lead::query()->notDeleted()->find((int) $leadId) : null;
    }
}
