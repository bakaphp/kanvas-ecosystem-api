<?php

declare(strict_types=1);

namespace Kanvas\Event\Appointments\Enums;

enum OutreachEnum: string
{
    case SENT = 'sent';
    case SKIPPED = 'skipped';
}
