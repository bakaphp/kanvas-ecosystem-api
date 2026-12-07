<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Notifications;

use Kanvas\Guild\Models\BaseModel;
use Kanvas\Notifications\Notification;
use Kanvas\Templates\Enums\EmailTemplateEnum;

/**
 * "The call you asked for is done": how a requested call ended, sent to whoever asked for it, on the
 * person who was called. In-app + push only, like the receptionist's messages.
 */
class RequestedCallOutcomeNotification extends Notification
{
    public function __construct(
        BaseModel $entity,
        array $data,
    ) {
        parent::__construct($entity, $data);
        $this->setType(EmailTemplateEnum::BLANK->value);
        $this->setData($data);
        $this->channels = ['push', 'database'];
    }
}
