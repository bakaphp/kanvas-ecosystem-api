<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Enums;

enum ConfigurationEnum: string
{
    case ACCESS_TOKEN = 'hubspot_access_token';
    case APP_SECRET = 'hubspot_app_secret';
}
