<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\Concerns;

use Baka\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Users\Actions\FindOrCreateCompanyUserAction;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * For commands declaring `--create-missing` and `--password`.
 */
trait CreatesDealerUsers
{
    /**
     * There is deliberately no default — a shared hardcoded password would be the
     * same on every dealer user this command ever created.
     */
    protected function newUserPasswordIsMissing(): bool
    {
        if (! (bool) $this->option('create-missing') || Str::trimToNull((string) $this->option('password')) !== null) {
            return false;
        }

        $this->error('--password is required when --create-missing=1 (pass --create-missing=0 to only map existing users).');

        return true;
    }

    /**
     * Null when users are only mapped (--create-missing=0).
     */
    protected function newUserPassword(): ?string
    {
        return (bool) $this->option('create-missing') ? (string) $this->option('password') : null;
    }

    /**
     * Null means skipped (already warned). A created user has `wasRecentlyCreated` set.
     */
    protected function findOrCreateDealerUser(
        Apps $app,
        Companies $company,
        string $email,
        string $firstname,
        string $lastname
    ): ?Users {
        try {
            $user = new FindOrCreateCompanyUserAction(
                $app,
                $company,
                $email,
                $firstname,
                $lastname
            )->execute($this->newUserPassword());
        } catch (Throwable $e) {
            $this->warn("Failed to add user {$email}: " . $e->getMessage());

            return null;
        }

        if ($user === null) {
            $this->warn("No Kanvas user for {$email} — skipped (create-missing disabled)");
        }

        return $user;
    }
}
