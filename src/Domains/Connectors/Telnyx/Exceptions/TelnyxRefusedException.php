<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Telnyx\Exceptions;

use Kanvas\Exceptions\ValidationException;

/**
 * A 4xx from Telnyx: it read the request and declined it, so the outcome is known and a retry
 * changes nothing. A timeout or a 5xx is never this — the message may have left.
 */
class TelnyxRefusedException extends ValidationException
{
    /**
     * Telnyx's 40300: the recipient texted STOP, and Telnyx blocks every send to them itself.
     */
    private const string BLOCKED_BY_STOP = '40300';

    public function __construct(
        public readonly string $telnyxCode,
        string $message
    ) {
        parent::__construct($message);
    }

    public function isOptOut(): bool
    {
        return $this->telnyxCode === self::BLOCKED_BY_STOP;
    }
}
