<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Listeners;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Handoffs\Actions\MoveHandoffAction;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffStageKindEnum;
use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\LeadMessageLedgerService;
use Kanvas\NervousSystem\Ledger\Events\LedgerEventAppended;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * A person of the company writing to the customer has seen the handoff, whether or not they pressed
 * the button. It only acknowledges: that the message answered what the customer needed is for the
 * handoff agent to judge.
 */
class AcknowledgeHandoffOnSellerMessageListener
{
    public const string REASON = 'A person of the company wrote to the customer.';

    private const array PERSON_SENDERS = ['user', LeadMessageLedgerService::SENDER_EXTERNAL];

    /** A campaign goes out under a person's name to hundreds of leads: nobody looked at this one. */
    private const string CAMPAIGN_TAG = 'campaign';

    public function handle(LedgerEventAppended $appended): void
    {
        $event = $appended->event;

        if ($event->event_type !== LeadMessageLedgerService::SENT
            || $event->source_entity_type !== Lead::class
            || ! in_array($event->payload['sender_type'] ?? null, self::PERSON_SENDERS, true)
            || ($event->payload['tag'] ?? null) === self::CAMPAIGN_TAG) {
            return;
        }

        // The message is already out: failing to mark the handoff must not reach its sender.
        try {
            $handoff = Handoff::query()
                ->where('apps_id', $event->apps_id)
                ->where('companies_id', $event->companies_id)
                ->where('leads_id', $event->source_entity_id)
                ->isOpenIs(true)
                ->where('created_at', '<=', $event->occurred_at)
                ->first();

            if ($handoff === null || $handoff->stage->kind !== HandoffStageKindEnum::GENERATED) {
                return;
            }

            new MoveHandoffAction(
                handoff: $handoff,
                to: HandoffStageKindEnum::ACKNOWLEDGED,
                by: $this->participant($handoff, (int) ($event->payload['sender_id'] ?? 0)),
                reason: self::REASON,
                messageId: (int) ($event->payload['message_id'] ?? 0) ?: null,
            )->execute();
        } catch (ValidationException) {
            // Someone moved it first: there is nothing left to acknowledge.
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Named only when the writer is on the handoff: anyone else acknowledges it as nobody. */
    private function participant(Handoff $handoff, int $userId): ?Users
    {
        return $userId > 0 && $handoff->users()->where('users_id', $userId)->exists()
            ? Users::query()->find($userId)
            : null;
    }
}
