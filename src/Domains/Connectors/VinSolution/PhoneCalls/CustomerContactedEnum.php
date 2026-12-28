<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\PhoneCalls;

/**
 * The "Contacted?" buttons of the Log Call window, as it sends them in `CustomerContactedCode`.
 */
enum CustomerContactedEnum: string
{
    case YES = 'Y';
    case NO = 'N';
    case MACHINE_ANSWERED = 'M';
}
