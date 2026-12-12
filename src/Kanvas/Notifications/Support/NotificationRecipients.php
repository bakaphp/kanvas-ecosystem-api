<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Support;

use Baka\Contracts\AppInterface;
use Baka\Users\Contracts\UserInterface;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Users\Models\RequestDeletedAccount;
use Kanvas\Users\Models\Users;

/**
 * A deleted, inactive or banned user, or one who asked to delete their account, gets nothing, on any
 * channel, whether the send goes to the user record or to the user's email address through
 * Notification::route('mail', ...).
 */
class NotificationRecipients
{
    public static function canReceive(UserInterface $user, AppInterface $app): bool
    {
        if ($user instanceof Users && $user->is_deleted) {
            return false;
        }

        if (! $user->isActive() || $user->isBanned()) {
            return false;
        }

        // Not a deActive() at request time: login refuses an inactive profile, and logging back in is how
        // the user cancels the request (RestoreUsersAccountContentActivity removes the row).
        $deletionRequested = RequestDeletedAccount::fromApp($app)
            ->where('users_id', $user->getId())
            ->notDeleted()
            ->exists();

        if ($deletionRequested) {
            return false;
        }

        try {
            $profile = $user->getAppProfile($app);
        } catch (ModelNotFoundException) {
            return true;
        }

        return $profile->isActive() && ! $profile->isBanned();
    }

    /**
     * Drops the addresses that belong only to users who cannot receive. An address with no user
     * behind it (a customer, a shared inbox) is kept.
     *
     * @param list<string> $emails
     * @return list<string>
     */
    public static function filterEmails(array $emails, AppInterface $app): array
    {
        if ($emails === []) {
            return [];
        }

        $receivableByEmail = [];
        foreach (Users::query()->whereIn('email', $emails)->get() as $user) {
            $email = strtolower(trim($user->email));
            $receivableByEmail[$email] = ($receivableByEmail[$email] ?? false) || self::canReceive($user, $app);
        }

        return array_values(array_filter(
            $emails,
            static fn (string $email): bool => $receivableByEmail[strtolower(trim($email))] ?? true
        ));
    }
}
