<?php

declare(strict_types=1);

namespace Kanvas\Connectors\RespondIO\Exceptions;

use Kanvas\Exceptions\ValidationException;

/**
 * Respond.io's 449: the contact was accepted and is still being created, so nothing else can be
 * done to it yet. It is a "try again later", not a refusal.
 */
class ContactNotReadyException extends ValidationException
{
}
