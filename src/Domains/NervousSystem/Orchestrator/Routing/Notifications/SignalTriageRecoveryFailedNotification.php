<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Notifications;

use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\Notifications\Notification;
use Override;

final class SignalTriageRecoveryFailedNotification extends Notification
{
    private int $reviewId;

    public function __construct(SignalReview $review)
    {
        $this->reviewId = $review->getId();
        parent::__construct($review->company, [
            'app' => $review->app,
            'company' => $review->company,
            'subject' => 'Signal review needs attention',
        ]);
        $this->channels = ['database', 'mail'];
    }

    #[Override]
    public function message(): string
    {
        return "Signal review #{$this->reviewId} is held. The Inbox is unavailable after automatic retries.";
    }

    #[Override]
    public function getEmailContent(): string
    {
        return $this->message();
    }
}
