<?php

declare(strict_types=1);

namespace Kanvas\Auth\Contracts;

use Baka\Contracts\AppInterface;

/**
 * Texts one-time codes it generates and checks itself, so the code never passes through Kanvas on the way out.
 */
interface PhoneVerificationProvider
{
    /**
     * @param string $phone E.164
     * @return string the id check() and cancel() take
     */
    public function send(AppInterface $app, string $phone): string;

    public function check(AppInterface $app, string $verificationId, string $code): bool;

    public function cancel(AppInterface $app, string $verificationId): void;
}
