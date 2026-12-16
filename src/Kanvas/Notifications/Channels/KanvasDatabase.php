<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Channels;

use Baka\Users\Contracts\UserInterface;
use Illuminate\Notifications\Notification;
use Kanvas\Notifications\Actions\CreateNotificationAction;
use Kanvas\Notifications\DataTransferObject\Notifications as NotificationsDto;
use Kanvas\Notifications\Interfaces\SendsRealtimeNotification;
use Throwable;

class KanvasDatabase
{
    public function send(object $notifiable, Notification $notification): void
    {
        $message = $notification->toKanvasDatabase($notifiable);
        $dto = NotificationsDto::from($message);
        $stored = new CreateNotificationAction($dto)->execute();

        if (! $notification instanceof SendsRealtimeNotification || ! $notifiable instanceof UserInterface) {
            return;
        }

        // The row is stored; a Pusher failure must not fail the job, or its retry stores it twice.
        try {
            foreach ($notification->toRealtime($notifiable, $stored) as $event) {
                broadcast($event);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
