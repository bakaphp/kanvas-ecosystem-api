<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Appointments\Notifications;

use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Notifications\Notification;
use Kanvas\Templates\Actions\EnsureGlobalTemplatesAction;

class MissedAppointmentNotification extends Notification
{
    public const string TEMPLATE_NAME = 'lead-missed-appointment';
    public const string TEMPLATE_PATH = 'views/emails/leadMissedAppointment.twig';

    /**
     * @param array<string, mixed> $data customer_name, appointment_at, company_name, agent_name,
     *                                   reschedule_after_hours, plus app and company
     */
    public function __construct(Lead $lead, array $data)
    {
        parent::__construct($lead, $data);
        $this->setType('blank');
        $this->setTemplateName(self::TEMPLATE_NAME);
        $this->setData($data);
        $this->setSubject('Missed appointment - ' . $data['customer_name']);
        $this->channels = ['mail'];
    }

    /**
     * Run before the first send, so a deploy needs no seeder run for this template.
     */
    public static function ensureTemplate(): void
    {
        new EnsureGlobalTemplatesAction([self::TEMPLATE_NAME => self::TEMPLATE_PATH])->execute();
    }
}
