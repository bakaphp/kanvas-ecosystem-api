<?php

declare(strict_types=1);

namespace Kanvas\Imports\Enums;

enum ImportRunTriggerEnum: string
{
    case SCHEDULE = 'schedule';
    case MANUAL = 'manual';
}
