<?php

declare(strict_types=1);

namespace App\GraphQL\Concerns;

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\Exceptions\AuthenticationException;
use Kanvas\Exceptions\ValidationException;

trait ConfirmsPassword
{
    use RunsOncePerRequest;

    private const int PASSWORD_ATTEMPTS = 5;
    private const int PASSWORD_ATTEMPTS_WINDOW = 900;

    /**
     * Asks the signed-in person for their password again, on the app they signed in to.
     */
    protected function confirmPassword(string $password): void
    {
        $this->assertFirstCallInRequest('password confirmation');

        $user = auth()->user();
        $attempts = 'password_confirmation:' . $user->getId();

        if (RateLimiter::tooManyAttempts($attempts, self::PASSWORD_ATTEMPTS)) {
            throw new ValidationException('Too many attempts. Please try again later.');
        }

        if (! Hash::check($password, (string) $user->getAppProfile(app(Apps::class))->password)) {
            RateLimiter::hit($attempts, self::PASSWORD_ATTEMPTS_WINDOW);

            throw new AuthenticationException('Current password is incorrect');
        }

        RateLimiter::clear($attempts);
    }
}
