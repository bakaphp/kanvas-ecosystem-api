<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Enums;

enum ConsentConfigurationEnum: string
{
    case DO_NOT_CONTACT = 'do_not_contact';
    case DO_NOT_CONTACT_REASON = 'do_not_contact_reason';
    case DO_NOT_CONTACT_AT = 'do_not_contact_at';
    case DO_NOT_CONTACT_SOURCE = 'do_not_contact_source';
    case DO_NOT_CONTACT_MATCH = 'do_not_contact_match';
    case CONFIRMATION_MESSAGE = 'opt_out_confirmation_message';
    case CONFIRMATION_SENT_AT = 'opt_out_confirmation_sent_at';
}
