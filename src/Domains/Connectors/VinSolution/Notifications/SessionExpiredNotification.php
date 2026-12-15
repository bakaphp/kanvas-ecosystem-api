<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A platform alert with no tenant entity or template behind it, so it is a plain mail message like
 * AppKeyNewSourceNotification.
 */
class SessionExpiredNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        protected string $companyName,
        protected int $companyId,
        protected string $detectedAt,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return new MailMessage()
            ->subject(sprintf('VinSolutions session expired: %s (%d)', $this->companyName, $this->companyId))
            ->line('VinSolutions refused the session stored for this company, and the refresh did not renew it.')
            ->line('Until it is renewed, stopping the response clock and syncing appointments fail for its leads.')
            ->line('Company: ' . $this->companyName . ' (ID: ' . $this->companyId . ')')
            ->line('Detected: ' . $this->detectedAt . ' UTC')
            ->line(
                'Sign in to VinSolutions again in the browser the session refresh reads from. '
                . 'The next refresh stores the new session; no new email is sent until it fails again.'
            );
    }
}
