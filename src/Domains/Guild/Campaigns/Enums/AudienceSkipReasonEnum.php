<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Enums;

enum AudienceSkipReasonEnum: string
{
    case NO_EMAIL = 'no_email';
    case INACTIVE = 'inactive';
    case BANNED = 'banned';
    case EXCLUDED_ROLE = 'excluded_role';
    case MARKETING_DISABLED = 'marketing_disabled';
    case BOUNCED = 'bounced';
    case DO_NOT_CONTACT = 'do_not_contact';
    case FREQUENCY_CAP = 'frequency_cap';
    case DUPLICATE = 'duplicate';
    case EMAIL_CHANGED = 'email_changed';
}
