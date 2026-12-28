<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Movipass\Enums;

enum OverwrittenVehicleVerdictEnum: string
{
    case RESTORE = 'restore';
    case CLEAR = 'clear';
    case OK = 'ok';
    case STAFF = 'staff';
}
