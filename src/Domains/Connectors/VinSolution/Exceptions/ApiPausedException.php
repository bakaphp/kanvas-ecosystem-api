<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Kanvas\Workflow\Contracts\SilentWorkflowException;

/**
 * The app's `VINSOLUTIONS_API_PAUSED` setting is on for this dealer: an expected skip, not a fault.
 */
class ApiPausedException extends VinSolutionException implements ShouldntReport, SilentWorkflowException
{
    public static function forDealer(int $dealerId): self
    {
        return new self('The VinSolutions API is paused for dealer ' . $dealerId);
    }
}
