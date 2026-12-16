<?php

declare(strict_types=1);

namespace Kanvas\ActionEngine\Engagements\Notifications;

use Baka\Users\Contracts\UserInterface;
use Illuminate\Notifications\Slack\SlackMessage;
use Kanvas\ActionEngine\Actions\Enums\ActionEnum;
use Kanvas\ActionEngine\Engagements\Actions\MessageNotificationTextAction;
use Kanvas\ActionEngine\Engagements\Enums\NotificationTemplateEnum;
use Kanvas\ActionEngine\Engagements\Models\Engagement;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Notifications\Events\RealtimeNotificationEvent;
use Kanvas\Notifications\Interfaces\SendsRealtimeNotification;
use Kanvas\Notifications\Models\Notifications;
use Kanvas\Notifications\Notification;

/**
 * The realtime half is the legacy SalesAssist API's ActionNotification push, which the extension
 * still listens for: every recipient gets it on their company channel, and a submitted import-ready
 * action (ActionEnum::isReadyToImport) also goes to the lead channel, where it raises the banner.
 */
class EngagementStatusChangedNotification extends Notification implements SendsRealtimeNotification
{
    public const string REALTIME_EVENT = 'newNotification';

    public array $channels = ['push', 'database', 'expo'];
    public string $slackChannel;
    protected bool $leadBanner = true;

    public function __construct(
        Engagement $engagement,
        array $data,
    ) {
        $data['company'] = $engagement->company;
        parent::__construct($engagement, $data);
        $this->setTemplateName(NotificationTemplateEnum::ENGAGEMENT_STATUS_CHANGED->value);
        $this->setDatabaseTemplateName(NotificationTemplateEnum::ENGAGEMENT_STATUS_CHANGED_DATABASE->value);
        $this->setData($data);
        $this->slackChannel = $data['slack_channel'] ?? $engagement->app->get('slack_channel', 'engagements');
    }

    public function toSlack($notifiable)
    {
        return (new SlackMessage())
            ->to($this->slackChannel) // Dynamically pulled
            ->text($this->renderTemplate(NotificationTemplateEnum::ENGAGEMENT_STATUS_CHANGED_SLACK->value));
    }

    public function withoutLeadBanner(): self
    {
        $this->leadBanner = false;

        return $this;
    }

    public function toRealtime(UserInterface $notifiable, Notifications $stored): array
    {
        /** @var Engagement $engagement */
        $engagement = $this->entity;
        $lead = $engagement->lead;

        if (! $lead instanceof Lead) {
            return [];
        }

        $channel = 'total-notification-counter-' . $notifiable->getId() . '-company-' . $this->branchId($lead);
        $payload = $this->realtimePayload($notifiable, $stored, $engagement);

        $events = [new RealtimeNotificationEvent($channel, self::REALTIME_EVENT, $payload)];

        // The stage the notification was raised for, not the message's current one: an "opened"
        // notification sent after the customer already submitted must not raise the banner.
        $message = [...(array) $engagement->message?->message, 'status' => $this->data['status'] ?? null];
        if ($this->leadBanner && ActionEnum::isReadyToImport($message)) {
            $events[] = new RealtimeNotificationEvent(
                $channel . '-lead-' . $lead->getId(),
                self::REALTIME_EVENT,
                $payload
            );
        }

        return $events;
    }

    /**
     * The extension subscribes with its user's current branch, which is the lead's store branch.
     */
    protected function branchId(Lead $lead): int
    {
        return $lead->companies_branches_id ?: (int) $lead->company?->defaultBranch?->getId();
    }

    protected function realtimePayload(UserInterface $notifiable, Notifications $stored, Engagement $engagement): array
    {
        return [
            'total' => (int) $notifiable->getAppProfile($this->app)->unread_notifications_count,
            'notification_type' => $stored->notification_type_id,
            'notification_type_key' => $this->getType()->key,
            'content' => $this->data['messageText'] ?? $stored->content,
            'title' => $this->data['subject'] ?? '',
            'user' => trim($notifiable->firstname . ' ' . $notifiable->lastname),
            'id' => $stored->getId(),
            'created_at' => (string) $stored->created_at,
            'lead' => new MessageNotificationTextAction($engagement)->contact(),
            'action' => $engagement->slug,
        ];
    }
}
