<?php

declare(strict_types=1);

namespace App\GraphQL\Concerns;

use Kanvas\Auth\Exceptions\AuthenticationException;

trait RunsOncePerRequest
{
    /**
     * Counted per HTTP request, whatever the number of operations in it.
     */
    protected function assertFirstCallInRequest(string $operation): void
    {
        $key = 'once_per_request.' . $operation;
        $attributes = request()->attributes;

        if ($attributes->has($key)) {
            throw new AuthenticationException('Only one ' . $operation . ' is allowed per request.');
        }

        $attributes->set($key, true);
    }
}
