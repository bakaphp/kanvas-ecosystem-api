<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Appointments\Enums;

enum OutreachEnum: string
{
    case SENT = 'sent';
    case SKIPPED = 'skipped';
}
