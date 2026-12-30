<?php

declare(strict_types=1);

namespace Kanvas\Guild\Appointments\Notifications;

use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Notifications\Notification;
use Kanvas\Templates\Actions\EnsureGlobalTemplatesAction;

class MissedAppointmentNotification extends Notification
{
    public const string TEMPLATE_NAME = 'missed-appointment';
    public const string TEMPLATE_PATH = 'views/emails/missedAppointment.twig';

    /**
     * @param array<string, mixed> $data customer_name, appointment_at, company_name, agent_name,
     *                                   reschedule_after_hours, plus app and company
     */
    public function __construct(Lead|People $attendee, array $data)
    {
        parent::__construct($attendee, $data);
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
