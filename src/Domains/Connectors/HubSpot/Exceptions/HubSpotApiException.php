<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Exceptions;

use RuntimeException;

final class HubSpotApiException extends RuntimeException
{
    /**
     * @param array<string, mixed> $body
     */
    public function __construct(
        public readonly int $status,
        public readonly array $body,
        string $method,
        string $path,
    ) {
        parent::__construct(sprintf(
            'HubSpot answered %d to %s %s: %s',
            $status,
            $method,
            $path,
            (string) ($body['message'] ?? 'no message')
        ));
    }

    public function isNotFound(): bool
    {
        return $this->status === 404;
    }
}
