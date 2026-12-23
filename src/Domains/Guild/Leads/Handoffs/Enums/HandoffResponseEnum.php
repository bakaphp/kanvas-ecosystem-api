<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Enums;

/**
 * What a person answers to "did you see this?" on a handoff.
 */
enum HandoffResponseEnum: string
{
    case YES = 'yes';
    case NO = 'no';
    case CANCEL = 'cancel';
}
