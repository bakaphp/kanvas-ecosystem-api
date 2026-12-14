<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Reynolds\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * An expected skip, not a fault: every caller of the insert already catches and fails its workflow,
 * so this only has to stay out of Sentry.
 */
class LeadPredatesReynoldsException extends ReynoldsException implements ShouldntReport
{
}
