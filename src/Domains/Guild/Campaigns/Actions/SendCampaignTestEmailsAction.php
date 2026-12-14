<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\DataTransferObject\UserCampaign as UserCampaignData;
use Kanvas\Guild\Campaigns\Notifications\CampaignNotification;
use Kanvas\Guild\Campaigns\Support\CampaignContent;
use Kanvas\Guild\Campaigns\Support\CampaignTemplateContext;
use Kanvas\Notifications\Actions\EnsureMarketingNotificationTypeAction;
use Kanvas\Notifications\Models\NotificationTypes;
use Kanvas\Users\Models\Users;

class SendCampaignTestEmailsAction
{
    private const string WITH_FIRST_NAME = 'with_first_name';
    private const string WITHOUT_FIRST_NAME = 'without_first_name';

    public function __construct(
        private readonly UserCampaignData $data,
        private readonly Users $to,
        private readonly ?string $sampleFirstName = null,
    ) {
    }

    public function execute(): array
    {
        $campaign = $this->data->toCampaign();
        $content = CampaignContent::load($campaign);
        $context = CampaignTemplateContext::forUser($campaign, $this->to);
        $firstNames = [
            self::WITH_FIRST_NAME => Str::trimToNull($this->sampleFirstName)
                ?? Str::trimToNull($this->to->firstname)
                ?? '',
            self::WITHOUT_FIRST_NAME => '',
        ];

        $marketingType = new EnsureMarketingNotificationTypeAction($this->data->app)->execute();
        $notifications = [];

        foreach ($firstNames as $variant => $firstName) {
            $notifications[$variant] = $this->notification(
                $marketingType,
                $content,
                [...$context, 'recipient' => [...$context['recipient'], 'firstname' => $firstName]],
                $variant
            );
        }

        foreach ($notifications as $notification) {
            if ($notification->via($this->to) === []) {
                throw new ValidationException(
                    'That user turned marketing email off, so the test would never reach them.'
                );
            }
        }

        foreach ($notifications as $notification) {
            $this->to->notifyNow($notification);
        }

        return [
            'variants' => array_keys($notifications),
            'unsubscribe_footer' => $content->hasUnsubscribeFooter(),
        ];
    }

    private function notification(
        NotificationTypes $marketingType,
        CampaignContent $content,
        array $context,
        string $variant
    ): CampaignNotification {
        $label = $variant === self::WITH_FIRST_NAME ? '[Test] ' : '[Test, no first name] ';

        return new CampaignNotification(
            marketingType: $marketingType,
            company: $this->data->company,
            template: $content->body,
            parentTemplate: $content->parent,
            templateContext: $context,
            subject: $label . $this->data->subject,
            destination: (string) $this->to->email,
            campaignUuid: 'test-' . Str::uuid(),
            recipientUuid: (string) Str::uuid(),
        );
    }
}
