<?php

declare(strict_types=1);

namespace Kanvas\Connectors\ESim\Exceptions;

use Kanvas\Exceptions\ValidationException;

/**
 * An eSim provider answered and refused the call. Carries what its support team needs to find the
 * call on their side. The request is stored in the run history, so never pass credentials in it.
 */
class ESimProviderException extends ValidationException
{
    public function __construct(
        string $message,
        public readonly string $endpoint,
        public readonly array $request = [],
        public readonly ?array $response = null,
        string|int|null $reason = null
    ) {
        parent::__construct($message, $reason);
    }

    public function providerCode(): string|int|null
    {
        return $this->reason;
    }
}
