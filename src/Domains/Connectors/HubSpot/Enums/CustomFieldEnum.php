<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Enums;

enum CustomFieldEnum: string
{
    public const NOTE_SLUG_PREFIX = 'hubspot-note:';

    case CONTACT_ID = 'hubspot_contact_id';
}
