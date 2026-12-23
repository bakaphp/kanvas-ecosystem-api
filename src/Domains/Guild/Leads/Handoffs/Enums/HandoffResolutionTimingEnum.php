<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Enums;

enum HandoffResolutionTimingEnum: string
{
    case ON_TIME = 'on_time';
    case LATE = 'late';
}
