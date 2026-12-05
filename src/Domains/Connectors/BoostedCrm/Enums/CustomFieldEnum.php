<?php

declare(strict_types=1);

namespace Kanvas\Connectors\BoostedCrm\Enums;

enum CustomFieldEnum: string
{
    /**
     * Sent by the form itself, so only the forms that opt in are forwarded.
     */
    case SEND_TO_BOOSTED_CRM = 'send_to_boosted_crm';
    case SENT_AT = 'BOOSTED_CRM_SENT_AT';
}
