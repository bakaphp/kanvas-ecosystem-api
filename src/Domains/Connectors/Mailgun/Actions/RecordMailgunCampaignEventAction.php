<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Mailgun\Actions;

use Baka\Contracts\AppInterface;
use Illuminate\Support\Carbon;
use Kanvas\Connectors\Mailgun\Enums\DeliveryStatusEnum;
use Kanvas\Connectors\Mailgun\Handlers\MailgunHandler;
use Kanvas\Connectors\Mailgun\Services\MailgunEngagementPayloadService;
use Kanvas\Guild\Campaigns\Actions\RecordCampaignProviderEventAction;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignProviderEvent;
use Kanvas\Guild\Campaigns\Enums\CampaignEffectEventEnum;
use Kanvas\Guild\Campaigns\Support\CampaignRouting;

final class RecordMailgunCampaignEventAction
{
    public function __construct(
        private readonly AppInterface $app,
        private readonly MailgunEngagementPayloadService $payload
    ) {
    }

    public function applies(): bool
    {
        return $this->event() !== null
            && CampaignRouting::verify($this->payload->userVariables())
            && RecordEmailEventOnDeliveryAction::findDelivery($this->app, $this->payload) === null;
    }

    public function execute(): array
    {
        $event = $this->event();

        return new RecordCampaignProviderEventAction(
            new CampaignProviderEvent(
                app: $this->app,
                provider: MailgunHandler::slug(),
                providerEventId: $this->providerEventId(),
                status: $event->toDeliveryStatus(),
                variables: $this->payload->userVariables(),
                recipientEmail: $this->payload->recipient(),
                occurredAt: $this->payload->occurredAt() ?? Carbon::now(),
                effect: $this->effect($event),
                providerCode: $this->payload->deliveryStatusCode() !== null
                    ? (string) $this->payload->deliveryStatusCode()
                    : null,
                providerMessage: $this->payload->deliveryStatusMessage(),
            )
        )->execute();
    }

    private function event(): ?DeliveryStatusEnum
    {
        return DeliveryStatusEnum::fromEvent($this->payload->event(), $this->payload->severity());
    }

    private function effect(DeliveryStatusEnum $event): ?CampaignEffectEventEnum
    {
        return match ($event) {
            DeliveryStatusEnum::FAILED => CampaignEffectEventEnum::FAILED,
            DeliveryStatusEnum::COMPLAINED => CampaignEffectEventEnum::COMPLAINED,
            DeliveryStatusEnum::UNSUBSCRIBED => CampaignEffectEventEnum::UNSUBSCRIBED,
            default => null,
        };
    }

    private function providerEventId(): string
    {
        $eventId = $this->payload->eventId();

        return $eventId !== ''
            ? $eventId
            : hash('sha256', json_encode($this->payload->eventData(), JSON_THROW_ON_ERROR));
    }
}
