<?php

declare(strict_types=1);

namespace Database\Seeders;

use Kanvas\Guild\Leads\Appointments\Notifications\MissedAppointmentNotification;
use Override;

class LeadMissedAppointmentTemplateSeeder extends GlobalEmailTemplateSeeder
{
    #[Override]
    protected function templates(): array
    {
        return [MissedAppointmentNotification::TEMPLATE_NAME => MissedAppointmentNotification::TEMPLATE_PATH];
    }
}
