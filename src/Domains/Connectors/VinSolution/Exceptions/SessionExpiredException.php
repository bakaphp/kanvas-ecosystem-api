<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Exceptions;

use Kanvas\Exceptions\ValidationException;

/**
 * The stored session no longer signs in: nothing works until someone signs in again.
 */
class SessionExpiredException extends ValidationException
{
    public function __construct()
    {
        parent::__construct('VinSolutions session is not authenticated');
    }
}
