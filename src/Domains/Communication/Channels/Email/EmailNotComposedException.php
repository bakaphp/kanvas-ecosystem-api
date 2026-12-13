<?php

declare(strict_types=1);

namespace Kanvas\Communication\Channels\Email;

use RuntimeException;

/**
 * The email could not be built (a missing or broken template), so nothing was handed to a mailer:
 * the delivery certainly never left, and DispatchDeliveryAction files it as failed, not unknown.
 */
final class EmailNotComposedException extends RuntimeException
{
}
