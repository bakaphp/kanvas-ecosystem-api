<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Mailgun\Actions;

use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Connectors\Mailgun\Enums\DeliveryStatusEnum;
use Kanvas\Connectors\Mailgun\Services\MailgunEngagementPayloadService;
use Kanvas\Guild\Customers\Actions\Communication\ApplyDoNotContactToEmailAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Repositories\PeoplesRepository;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\Message;

/**
 * What a Mailgun event says about the address it was sent to, written on every person of the
 * sending company who has it. Mail that reached the mailbox verifies the address and a permanent
 * failure marks it bounced, each at the time Mailgun gives, so an event that arrives late cannot
 * undo a newer one. A spam complaint or an unsubscribe is the person asking us to stop, and a stop
 * request is person-wide (see Guild/Customers/CLAUDE.md), so it goes through the same action a STOP
 * text does.
 */
final class ApplyEmailEventToRecipientAction
{
    public function __construct(
        private readonly Delivery $delivery,
        private readonly DeliveryStatusEnum $event,
        private readonly MailgunEngagementPayloadService $payload,
    ) {
    }

    public function execute(): void
    {
        if (! $this->event->provesAddress() && $this->event !== DeliveryStatusEnum::FAILED) {
            return;
        }

        $recipient = $this->payload->recipient() ?: (string) $this->delivery->to_address;
        if ($recipient === '') {
            return;
        }

        $people = PeoplesRepository::getByAnyContact(
            app: $this->delivery->app,
            company: $this->delivery->company,
            emails: [$recipient],
        )->get();
        $occurredAt = $this->payload->occurredAt();

        foreach ($people as $person) {
            /** @var People $person */
            if ($this->event === DeliveryStatusEnum::FAILED) {
                $person->markEmailBounced($recipient, $occurredAt);

                continue;
            }

            $person->markEmailVerified($recipient, $occurredAt);
        }

        if ($this->event->isStopRequest()) {
            new ApplyDoNotContactToEmailAction(
                app: $this->delivery->app,
                company: $this->delivery->company,
                email: $recipient,
                reason: $this->event === DeliveryStatusEnum::COMPLAINED
                    ? 'Marked our email as spam (Mailgun complaint)'
                    : 'Unsubscribed through Mailgun',
                lead: $this->leadOf(),
            )->execute();
        }
    }

    /**
     * A delivery is filed per person; the lead it was sent about hangs off its message.
     */
    private function leadOf(): ?Lead
    {
        $message = $this->delivery->message_id !== null
            ? Message::query()->find($this->delivery->message_id)
            : null;

        $lead = $message?->entity(Lead::class);

        return $lead instanceof Lead ? $lead : null;
    }
}
