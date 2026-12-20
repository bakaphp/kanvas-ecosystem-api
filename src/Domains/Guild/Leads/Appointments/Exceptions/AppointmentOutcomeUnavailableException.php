<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Appointments\Exceptions;

use RuntimeException;

/**
 * The CRM could not say whether the customer came. The appointment stays pending: an unread CRM is
 * never taken as a no-show.
 */
class AppointmentOutcomeUnavailableException extends RuntimeException
{
}
