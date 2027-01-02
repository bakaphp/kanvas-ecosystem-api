<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Notifications;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Notifications\Notification;
use Override;

class SignalTriageRecoveryFailedNotification extends Notification
{
    public function __construct(Companies $company, Apps $app, private readonly int $reviewId)
    {
        parent::__construct($company, ['app' => $app, 'company' => $company]);
        $this->setType('blank');
        $this->setSubject('Signal review needs attention');
        $this->channels = ['mail'];
    }

    #[Override]
    public function getEmailContent(): string
    {
        return "Review #{$this->reviewId} is held because the company Inbox is unavailable.";
    }
}
