<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Exceptions;

use RuntimeException;

/**
 * HubSpot rejected the refresh token: the app was uninstalled or its access revoked. Only connecting
 * again fixes it, so callers stop instead of retrying.
 */
final class HubSpotConnectionLostException extends RuntimeException
{
}
