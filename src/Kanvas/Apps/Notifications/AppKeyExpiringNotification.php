<?php

declare(strict_types=1);

namespace Kanvas\Apps\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AppKeyExpiringNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        protected string $keyName,
        protected string $clientId,
        protected int $appId,
        protected string $appName,
        protected string $expiresAt,
        protected int $daysLeft,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $when = match ($this->daysLeft) {
            0 => 'today',
            1 => 'tomorrow',
            default => 'in ' . $this->daysLeft . ' days',
        };

        return new MailMessage()
            ->subject(sprintf('App key "%s" expires %s (%s)', $this->keyName, $when, $this->appName))
            ->line(
                'An app key is about to expire. After that date, whatever uses it stops working '
                . 'and its owner cannot open the app in Kanvas.'
            )
            ->line('App: ' . $this->appName . ' (ID: ' . $this->appId . ')')
            ->line('Key: ' . $this->keyName . ' (client id ' . $this->clientId . ')')
            ->line('Expires: ' . $this->expiresAt . ' UTC')
            ->line(
                'To keep it working, a Kanvas administrator can move the date: '
                . 'php artisan kanvas:app-key-revoke ' . $this->appId . ' --key=' . $this->clientId
                . ' --expires-at="YYYY-MM-DD 23:59:59"'
            );
    }
}
