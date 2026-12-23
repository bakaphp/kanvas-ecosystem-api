<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Campaigns\Enums\CampaignEffectEventEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignEventStateEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignEvent;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Customers\Actions\Communication\ApplyDoNotContactToEmailAction;
use Kanvas\Notifications\Actions\DisableNotificationTypeAction;
use Kanvas\Notifications\Actions\EnsureMarketingNotificationTypeAction;
use Kanvas\Notifications\Actions\SuppressEmailAddressAction;
use Kanvas\Notifications\Enums\EmailSuppressionReasonEnum;
use Kanvas\Notifications\Models\NotificationTypes;
use Kanvas\Notifications\Repositories\NotificationSettingsRepository;
use Kanvas\Users\Models\Users;

class ApplyCampaignEventAction
{
    public function __construct(
        private readonly CampaignEvent $record,
    ) {
    }

    public function execute(): void
    {
        CampaignEvent::query()->whereKey($this->record->getKey())->increment('attempts');

        $app = Apps::getById((int) $this->record->apps_id);

        if (CampaignEffectEventEnum::from($this->record->event) === CampaignEffectEventEnum::FAILED) {
            $this->suppressAddress($app);
        } else {
            $this->stopContacting($app);
        }

        CampaignEvent::query()->whereKey($this->record->getKey())->update([
            'state' => CampaignEventStateEnum::APPLIED->value,
            'applied_at' => Carbon::now(),
        ]);
        $this->record->refresh();
    }

    private function suppressAddress(Apps $app): void
    {
        $payload = $this->record->payload;
        $email = $this->email();

        if ($email === '') {
            return;
        }

        $recipient = CampaignRecipient::query()
            ->fromApp($app)
            ->where('uuid', (string) $payload['recipient_uuid'])
            ->first();
        $code = $payload['provider_code'] ?? null;

        new SuppressEmailAddressAction(
            app: $app,
            email: $email,
            reason: EmailSuppressionReasonEnum::HARD_BOUNCE,
            source: $this->record->provider,
            occurredAt: $this->record->occurred_at,
            providerCode: $code !== null ? (string) $code : null,
            detail: $payload['provider_message'] ?? null,
            usersId: (int) $payload['user_id'],
            campaignRecipientId: $recipient?->getId(),
        )->execute();
    }

    private function stopContacting(Apps $app): void
    {
        $user = Users::query()->find((int) $this->record->payload['user_id']);

        if ($user !== null) {
            $type = new EnsureMarketingNotificationTypeAction($app)->execute();

            if ($this->userChoseMarketingAfterTheEvent($user, $app, $type)) {
                return;
            }

            new DisableNotificationTypeAction($user, $type)->execute();
        }

        $this->flagPeopleHoldingTheAddress($app);
    }

    private function userChoseMarketingAfterTheEvent(Users $user, Apps $app, NotificationTypes $type): bool
    {
        $setting = NotificationSettingsRepository::getNotificationSettingsByType($user, $app, $type);

        return $setting !== null
            && $setting->isEnable()
            && $setting->updated_at !== null
            && Carbon::parse($setting->updated_at)->greaterThan($this->record->occurred_at);
    }

    private function flagPeopleHoldingTheAddress(Apps $app): void
    {
        $email = $this->email();
        $campaign = Campaign::query()
            ->fromApp($app)
            ->where('uuid', (string) $this->record->payload['campaign_uuid'])
            ->first();

        if ($email === '' || $campaign === null) {
            return;
        }

        new ApplyDoNotContactToEmailAction(
            app: $app,
            company: $campaign->company,
            email: $email,
            reason: $this->record->event === CampaignEffectEventEnum::COMPLAINED->value
                ? 'Marked a campaign email as spam'
                : 'Unsubscribed from a campaign email',
        )->execute();
    }

    private function email(): string
    {
        return (string) ($this->record->payload['email'] ?? '');
    }
}
