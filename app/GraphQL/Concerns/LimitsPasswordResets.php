<?php

declare(strict_types=1);

namespace App\GraphQL\Concerns;

use Baka\Support\IPInfo;
use Illuminate\Support\Facades\RateLimiter;
use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ValidationException;

trait LimitsPasswordResets
{
    /**
     * Counted by what was typed, so an unknown account runs out like a real one.
     */
    protected function limitPasswordReset(
        Apps $app,
        string $action,
        string $identifier,
        int $perAccount,
        int $perIp
    ): void {
        $prefix = 'password_reset_code:' . $app->getId() . ':' . $action;
        $limits = [
            $prefix . ':ip:' . IPInfo::getClientIp() => $perIp,
            $prefix . ':account:' . sha1(strtolower(trim($identifier))) => $perAccount,
        ];

        foreach ($limits as $key => $perHour) {
            $allowed = RateLimiter::attempt(
                $key,
                $perHour,
                static fn (): bool => true,
                3600
            );

            if (! $allowed) {
                throw new ValidationException('Too many requests. Please try again later.', 'too_many_requests');
            }
        }
    }
}
