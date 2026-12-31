<?php

declare(strict_types=1);

namespace Kanvas\Apps\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A plain mail message like AppKeyNewSourceNotification: it has to reach the key's owner whatever
 * templates or mail settings the app has.
 */
class AppKeyRotatedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        protected string $keyName,
        protected string $appName,
        protected string $rotatedAt,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return new MailMessage()
            ->subject('A new admin key was created for ' . $this->appName)
            ->line('Your admin key "' . $this->keyName . '" for ' . $this->appName . ' was replaced on ' . $this->rotatedAt . ' UTC.')
            ->line('The previous key no longer works. Update any server that uses it.')
            ->line('If this was not you, change your password and contact support.');
    }
}
