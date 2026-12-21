<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Mailgun\Actions;

use Baka\Contracts\AppInterface;
use Illuminate\Support\Facades\Cache;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Mailgun\Enums\DeliveryStatusEnum;
use Kanvas\Connectors\Mailgun\Services\MailgunEngagementPayloadService;
use Kanvas\Guild\Campaigns\Actions\RecordCampaignRecipientOpenAction;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;

/**
 * A Mailgun `opened` event: the email's `read` on its delivery, which is the status its message
 * shows, the recipient's address verified, and the campaign slot opened. The conversation gets no
 * line of its own for an open.
 */
final class RecordMailgunOpenAction
{
    private const int DEDUPE_TTL_SECONDS = 86400;

    /**
     * @param Companies $receiverCompany whose receiver the event reached; only the tenant of an open
     *        with no delivery on record
     */
    public function __construct(
        private readonly AppInterface $app,
        private readonly Companies $receiverCompany,
        private readonly MailgunEngagementPayloadService $payload
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(): array
    {
        // Mail Privacy Protection and scanners open a mail seconds after delivery whether or not
        // anyone read it.
        if ($this->payload->bot() !== '') {
            return ['message' => 'Automated open (' . $this->payload->bot() . '), ignored'];
        }

        $eventId = $this->payload->eventId();
        if ($eventId !== '' && ! Cache::add('mailgun:email-opened:' . $eventId, true, self::DEDUPE_TTL_SECONDS)) {
            return ['message' => 'Duplicate delivery'];
        }

        $delivery = RecordEmailEventOnDeliveryAction::findDelivery($this->app, $this->payload);
        // One sending domain serves several companies through one receiver, so the campaign slot the
        // event names is looked up in the company that sent the mail, not the receiver's.
        $company = $delivery?->company ?? $this->receiverCompany;

        $result = [...$this->recordOnDelivery($delivery), ...$this->recordOnCampaignRecipient($company)];

        $recorded = isset($result['delivery_id']) || isset($result['campaign_recipient_id']);

        return [
            'message' => $recorded
                ? 'Recorded'
                : 'Open matches no delivery or campaign recipient, nothing to record',
            ...$result,
        ];
    }

    /**
     * The open is the email's `read`, the same as WhatsApp's: matched by Message-Id like a delivery
     * event.
     *
     * @return array<string, mixed>
     */
    private function recordOnDelivery(?Delivery $delivery): array
    {
        if ($delivery === null) {
            return [];
        }

        new RecordEmailEventOnDeliveryAction($delivery, DeliveryStatusEnum::OPENED, $this->payload)
            ->execute();
        new ApplyEmailEventToRecipientAction($delivery, DeliveryStatusEnum::OPENED, $this->payload)
            ->execute();

        return ['delivery_id' => $delivery->getId(), 'delivery_status' => $delivery->status->value];
    }

    /**
     * @return array<string, mixed>
     */
    private function recordOnCampaignRecipient(Companies $company): array
    {
        $recipientId = $this->payload->userVariable('campaign_recipient_id');
        if ($recipientId === null || $recipientId === '') {
            return [];
        }

        /** @var CampaignRecipient|null $recipient */
        $recipient = CampaignRecipient::query()
            ->whereKey((int) $recipientId)
            ->fromApp($this->app)
            ->fromCompany($company->getId())
            ->notDeleted()
            ->first();

        if ($recipient === null) {
            return ['campaign_recipient' => 'campaign_recipient_id ' . $recipientId . ' not found in this tenant'];
        }

        return [
            'campaign_recipient_id' => $recipient->getId(),
            'campaign_first_open' => new RecordCampaignRecipientOpenAction($recipient)->execute(),
        ];
    }
}
