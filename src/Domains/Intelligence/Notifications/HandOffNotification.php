<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Notifications;

use Baka\Contracts\CompanyInterface;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Enums\HandOffTemplateEnum;
use Kanvas\Notifications\Notification;

class HandOffNotification extends Notification
{
    public array $channels = ['mail', 'push', 'expo', 'sms', 'database'];

    public function __construct(
        Lead $lead,
        string $templateName,
        array $data
    ) {
        parent::__construct($lead, $data);
        $this->setType('blank');
        $this->setTemplateName($templateName);
        $this->setData($data);
        $this->setSubject('Lead Handoff Notification - ' . $lead->people->name);
        $this->setPushTemplateName(HandOffTemplateEnum::PUSH->value);
        $this->setSmsTemplateName(HandOffTemplateEnum::SMS->value);
        $this->setDatabaseTemplateName(HandOffTemplateEnum::SMS->value);
    }

    /** SMS wins when a company sets both flags: it is the narrower channel of the two. */
    public function narrowToCompanyChannels(CompanyInterface $company): void
    {
        if ((bool) $company->get('ai_human_handoff_only_sms')) {
            $this->channels = ['sms'];
        } elseif ((bool) $company->get('ai_human_handoff_only_mail')) {
            $this->channels = ['mail'];
        }
    }

    public function setChannelOnlyPush(): void
    {
        $this->channels = ['push', 'expo'];
    }
}
