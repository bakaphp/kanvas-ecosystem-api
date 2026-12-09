<?php

declare(strict_types=1);

namespace Database\Seeders;

use Kanvas\Connectors\HubSpot\Notifications\HubSpotDisconnectedNotification;
use Override;

class HubSpotEmailTemplateSeeder extends GlobalEmailTemplateSeeder
{
    #[Override]
    protected function templates(): array
    {
        return [
            HubSpotDisconnectedNotification::TEMPLATE_NAME => 'views/emails/connectors/hubspot/hubspot_disconnected.twig',
        ];
    }
}
