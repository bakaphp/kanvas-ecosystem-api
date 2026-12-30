<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Exceptions;

use RuntimeException;

class SigningSecretNotConfigured extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('CAMPAIGN_SIGNING_SECRET is not configured.');
    }
}
