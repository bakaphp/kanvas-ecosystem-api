<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Movipass\Enums;

enum OverwrittenVehicleVerdictEnum: string
{
    case WRONG = 'wrong';
    case OK = 'ok';
    case STAFF = 'staff';
}
