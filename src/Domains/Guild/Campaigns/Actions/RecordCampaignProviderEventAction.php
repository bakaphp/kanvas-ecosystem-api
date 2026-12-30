<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Kanvas\Guild\Campaigns\DataTransferObject\CampaignProviderEvent;
use Kanvas\Guild\Campaigns\Enums\CampaignEffectEventEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignEventStateEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignEvent;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Support\CampaignRouting;

class RecordCampaignProviderEventAction
{
    public function __construct(
        private readonly CampaignProviderEvent $event,
    ) {
    }

    public function execute(): array
    {
        $routing = $this->event->variables;

        if (! CampaignRouting::verify($routing)) {
            return ['message' => 'Campaign routing does not verify, ignored'];
        }

        if ((int) $routing['app_id'] !== $this->event->app->getId()) {
            return ['message' => 'Campaign routing was signed for another app, ignored'];
        }

        $settled = $this->settleRecipient();

        if ($this->event->effect === null) {
            return $settled ?? ['message' => 'No recipient row for this event, ignored'];
        }

        return [
            'message' => 'Campaign provider event recorded',
            ...($settled ?? []),
            ...$this->recordAndApplyEffect($this->event->effect),
        ];
    }

    private function settleRecipient(): ?array
    {
        $recipient = $this->recipient();
        $next = CampaignRecipientStatusEnum::fromProviderStatus($this->event->status);

        if ($recipient === null || $next === null) {
            return null;
        }

        return [
            'message' => 'Campaign recipient settled',
            'campaign_recipient_id' => $recipient->getId(),
            'advanced' => $recipient->advanceTo($next, $this->failureReason($next)),
            'status' => $recipient->status,
        ];
    }

    private function failureReason(CampaignRecipientStatusEnum $next): ?string
    {
        return $next === CampaignRecipientStatusEnum::FAILED ? $this->event->providerMessage : null;
    }

    private function recipient(): ?CampaignRecipient
    {
        $campaign = Campaign::query()
            ->fromApp($this->event->app)
            ->where('uuid', (string) $this->event->variables['campaign_uuid'])
            ->first();

        if ($campaign === null) {
            return null;
        }

        return CampaignRecipient::query()
            ->fromApp($this->event->app)
            ->where('lead_campaigns_id', $campaign->getId())
            ->where('uuid', (string) $this->event->variables['recipient_uuid'])
            ->first();
    }

    private function recordAndApplyEffect(CampaignEffectEventEnum $effect): array
    {
        $record = $this->record($effect);

        if ($record->state === CampaignEventStateEnum::APPLIED) {
            return ['effect' => 'already applied', 'campaign_event_id' => $record->getKey()];
        }

        new ApplyCampaignEventAction($record)->execute();

        return ['effect' => 'applied', 'campaign_event_id' => $record->getKey()];
    }

    private function record(CampaignEffectEventEnum $effect): CampaignEvent
    {
        $identity = [
            'provider' => $this->event->provider,
            'provider_event_id' => $this->event->providerEventId,
        ];

        return CampaignEvent::query()->firstOrCreate($identity, $this->attributes($effect));
    }

    private function attributes(CampaignEffectEventEnum $effect): array
    {
        $routing = $this->event->variables;

        return [
            'apps_id' => $this->event->app->getId(),
            'event' => $effect->value,
            'state' => CampaignEventStateEnum::PENDING,
            'recipient_uuid' => (string) $routing['recipient_uuid'],
            'users_id' => (int) $routing['user_id'],
            'occurred_at' => $this->event->occurredAt,
            'attempts' => 0,
            'payload' => [
                'app_id' => (int) $routing['app_id'],
                'user_id' => (int) $routing['user_id'],
                'campaign_uuid' => (string) $routing['campaign_uuid'],
                'recipient_uuid' => (string) $routing['recipient_uuid'],
                'email' => $this->event->recipientEmail,
                'event' => $effect->value,
                'occurred_at' => $this->event->occurredAt->toIso8601String(),
                'provider_code' => $this->event->providerCode,
                'provider_message' => $this->event->providerMessage,
            ],
        ];
    }
}
