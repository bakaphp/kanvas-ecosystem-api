<?php

declare(strict_types=1);

namespace Kanvas\Auth\Services;

use Baka\Support\Str;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException as EloquentModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Timebox;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\Contracts\PhoneVerificationProvider;
use Kanvas\Auth\Enums\PasswordResetChannelEnum;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Notifications\Support\NotificationRecipients;
use Kanvas\Notifications\Templates\ResetPasswordCode;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * One pending code per user, whatever contact it went to.
 */
class PasswordResetCode
{
    private const int LIFETIME_MINUTES = 10;
    private const int MAX_TRIES = 5;
    // A user has up to four contacts and may need to try them all.
    private const int SENDS_PER_HOUR = 5;
    private const int SENDS_PER_DAY = 10;
    // Longer than a usual Twilio check, so a wrong code takes the same time for every account.
    private const int FAILED_CHECK_MICROSECONDS = 1_000_000;

    public function __construct(
        protected Apps $app,
        protected PhoneVerificationProvider $phoneVerification
    ) {
    }

    /**
     * Every contact a code can go to, masked enough for its owner to recognise and nobody else to use.
     *
     * @return list<array{id: string, channel: string, hint: string}>
     */
    public function options(string $identifier): array
    {
        $user = $this->reachableUser($identifier);
        $options = [];

        foreach ($user === null ? [] : $this->contacts($user) as $id => $contact) {
            $options[] = [
                'id' => $id,
                'channel' => $contact['channel']->value,
                'hint' => $contact['channel'] === PasswordResetChannelEnum::SMS
                    ? '•••-•••-' . substr($contact['address'], -4)
                    : Str::maskEmailKeepingEnds($contact['address']),
            ];
        }

        return $options;
    }

    /**
     * Does nothing when there is no such account or the option is not one of its own.
     */
    public function send(string $identifier, string $optionId): void
    {
        $user = $this->reachableUser($identifier);
        $contact = $user === null ? null : $this->contacts($user)[$optionId] ?? null;

        if ($contact === null) {
            return;
        }

        $this->locked($user, function () use ($user, $contact): void {
            if ($this->countSend($user)) {
                $this->replaceCode($user, $contact);
            }
        });
    }

    /**
     * @throws ValidationException the same one whatever the reason
     * @return string the hash_key ForgotPassword::reset() takes
     */
    public function verify(string $identifier, string $code): string
    {
        return new Timebox()->call(function (Timebox $timebox) use ($identifier, $code): string {
            $user = $this->findUser($identifier);

            if ($user === null || ! $this->consume($user, trim($code))) {
                throw new ValidationException('The code is invalid or has expired.', 'invalid_code');
            }

            $timebox->returnEarly();

            return $user->generateForgotHash($this->app);
        }, self::FAILED_CHECK_MICROSECONDS);
    }

    /**
     * The request is limited by what was typed, and an email and a username can be the same user.
     *
     * @return bool false, with nothing counted, once either limit is reached
     */
    private function countSend(Users $user): bool
    {
        $hourly = $this->key($user) . ':sends';
        $daily = $this->key($user) . ':sends:day';

        if (RateLimiter::tooManyAttempts($hourly, self::SENDS_PER_HOUR)
            || RateLimiter::tooManyAttempts($daily, self::SENDS_PER_DAY)
        ) {
            return false;
        }

        RateLimiter::hit($hourly, 3600);
        RateLimiter::hit($daily, 86400);

        return true;
    }

    /**
     * @param array{channel: PasswordResetChannelEnum, address: string} $contact
     */
    private function replaceCode(Users $user, array $contact): void
    {
        $key = $this->key($user);
        $previous = Cache::get($key);
        Cache::forget($key);

        // While a verification is pending Twilio texts its same code again.
        if (isset($previous['verification_id'])) {
            try {
                $this->phoneVerification->cancel($this->app, $previous['verification_id']);
            } catch (Throwable $e) {
                // The old code is already forgotten here, and the user still needs the new one.
                report($e);
            }
        }

        if ($contact['channel'] === PasswordResetChannelEnum::SMS) {
            $this->store($key, [
                'verification_id' => $this->phoneVerification->send($this->app, $contact['address']),
            ]);

            return;
        }

        ResetPasswordCode::ensureTemplate();

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $this->store($key, ['hash' => $this->hash($user, $code)]);

        $user->notify(new ResetPasswordCode($user, [
            'subject' => $this->app->name . ' - Your password reset code',
            'app' => $this->app,
            'code' => $code,
            'email' => $contact['address'],
        ]));
    }

    private function consume(Users $user, string $code): bool
    {
        try {
            return $this->locked($user, function () use ($user, $code): bool {
                $key = $this->key($user);
                $pending = Cache::get($key);

                if ($pending === null
                    || $pending['expires_at'] <= now()->getTimestamp()
                    || $pending['tries'] >= self::MAX_TRIES
                ) {
                    return false;
                }

                // Kept once it is dead, so the next send can cancel it at the provider.
                $pending['tries']++;
                Cache::put($key, $pending, self::LIFETIME_MINUTES * 60);

                $matches = isset($pending['verification_id'])
                    ? $this->phoneVerification->check($this->app, $pending['verification_id'], $code)
                    : hash_equals($pending['hash'], $this->hash($user, $code));

                return $matches && Cache::forget($key);
            });
        } catch (LockTimeoutException) {
            return false;
        } catch (Throwable $e) {
            // Not report(): Sentry would attach the request, and the code is in it.
            Log::error('password_reset_code.check_failed', [
                'app_id' => $this->app->getId(),
                'user_id' => $user->getId(),
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function store(string $key, array $code): void
    {
        Cache::put($key, [
            ...$code,
            'tries' => 0,
            'expires_at' => now()->addMinutes(self::LIFETIME_MINUTES)->getTimestamp(),
        ], self::LIFETIME_MINUTES * 60);
    }

    /**
     * Two calls at once would otherwise read the same number of tries or sends.
     */
    private function locked(Users $user, Closure $callback): mixed
    {
        return Cache::lock($this->key($user) . ':lock', 60)->block(10, $callback);
    }

    private function reachableUser(string $identifier): ?Users
    {
        $user = $this->findUser($identifier);

        return $user !== null && NotificationRecipients::canReceive($user, $this->app) ? $user : null;
    }

    private function findUser(string $identifier): ?Users
    {
        try {
            return new ForgotPassword($this->app)->findUser($identifier);
        } catch (EloquentModelNotFoundException | ModelNotFoundException) {
            return null;
        }
    }

    /**
     * Never `phone_number`: it is the office line.
     *
     * @return array<string, array{channel: PasswordResetChannelEnum, address: string}> by option id
     */
    private function contacts(Users $user): array
    {
        $phones = array_filter([
            Str::toNanpE164($user->getAppProfile($this->app)->two_step_phone_number),
            Str::toNanpE164($user->cell_phone_number),
        ]);
        $emails = array_filter(
            [trim((string) $user->email), trim((string) $user->getAlternativeEmail())],
            static fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false
        );
        $contacts = [];

        foreach ($phones as $phone) {
            $contacts[$this->optionId($user, $phone)] = [
                'channel' => PasswordResetChannelEnum::SMS,
                'address' => $phone,
            ];
        }

        // ??= so that of two spellings of one address the main one stays.
        foreach ($emails as $email) {
            $contacts[$this->optionId($user, strtolower($email))] ??= [
                'channel' => PasswordResetChannelEnum::EMAIL,
                'address' => $email,
            ];
        }

        return $contacts;
    }

    /**
     * Keyed and tied to the user, so it tells nothing about the contact and fits no other account. The
     * prefix keeps PHP from turning an all-digit id into an int array key.
     */
    private function optionId(Users $user, string $address): string
    {
        return 'c_' . substr($this->hash($user, 'option:' . $address), 0, 32);
    }

    /**
     * Keyed, because a plain hash of six digits is undone by trying them all.
     */
    private function hash(Users $user, string $value): string
    {
        return hash_hmac('sha256', $this->key($user) . ':' . $value, (string) config('app.key'));
    }

    private function key(Users $user): string
    {
        return 'password_reset_code:' . $this->app->getId() . ':' . $user->getId();
    }
}
