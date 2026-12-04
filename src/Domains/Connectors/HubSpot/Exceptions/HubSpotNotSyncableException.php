<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Exceptions;

use RuntimeException;

/**
 * The record can't reach HubSpot as it is (its pipeline was refused, its stage isn't there). Expected,
 * so it fails the run visibly without reaching Sentry.
 */
final class HubSpotNotSyncableException extends RuntimeException
{
}
