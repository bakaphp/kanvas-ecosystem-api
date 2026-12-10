<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Notifications;

use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Notifications\Notification;
use Kanvas\Users\Models\Users;
use Override;

class LeadNotification extends Notification
{
    public function __construct(
        protected Lead $lead,
        protected string $message,
        protected array $enabledChannels,
        ?Users $fromUser = null,
        protected string $title = 'Reminder Notification',
    ) {
        parent::__construct($lead, [
            'company' => $lead->company,
            'fromUser' => $fromUser,
        ]);

        $this->channels = $enabledChannels;
    }

    #[Override]
    public function getNotificationTitle(): string
    {
        return $this->title . ' - ' . $this->lead->people->name;
    }

    #[Override]
    public function getEmailContent(): string
    {
        return $this->message;
    }

    #[Override]
    protected function getSmsTemplate(): string
    {
        return $this->message;
    }

    protected function getPushTemplate(): string
    {
        return json_encode([
            'message' => $this->message,
            'title' => $this->title,
            'subtitle' => $this->lead->people->name,
            'apps_id' => $this->lead->app->getId(),
            'data' => [
                'lead_id' => $this->lead->getId(),
            ],
        ]);
    }
}
