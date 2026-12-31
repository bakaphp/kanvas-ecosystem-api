<?php

declare(strict_types=1);

namespace App\GraphQL\Concerns;

use Baka\Support\DateHelper;
use DateTimeInterface;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\AppAccessToken;
use Kanvas\Users\Models\Users;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;

/**
 * Resolves the acting tenant context (logged-in user + current app + current company) for a GraphQL
 * resolver, and normalizes GraphQL date inputs. Shared across domain resolvers.
 */
trait ResolvesActingContext
{
    protected function actingContext(): ActingContext
    {
        $user = auth()->user();

        return new ActingContext(
            $user,
            app(Apps::class),
            $user->getCurrentCompany()
        );
    }

    /**
     * KanvasAppKeyMiddleware installs the key's owner as auth()->user() only when the request carries
     * no bearer token, so this is the same condition it used: true means the "logged-in" user is the
     * key's system user, not a person.
     */
    protected function actingThroughAppKeyOnly(): bool
    {
        return app()->bound(AppKey::class) && empty(request()->bearerToken());
    }

    protected function actingThroughAccessToken(): bool
    {
        return app()->bound(AppAccessToken::class);
    }

    /**
     * An app key on its own is not a person, and with someone's login it is only as good as that login.
     */
    protected function mayReadCredentials(): bool
    {
        $user = auth()->user();

        if (! $user instanceof Users) {
            return false;
        }

        if (! app()->bound(AppKey::class) || $this->actingThroughAccessToken()) {
            return $user->isAdmin();
        }

        return ! $this->actingThroughAppKeyOnly() && $user->isOwnerOf(app(Apps::class));
    }

    /**
     * For anything that would outlast the token: keys, and the email and password people sign in with.
     */
    protected function refuseAccessToken(): void
    {
        if ($this->actingThroughAccessToken()) {
            throw new AuthorizationException('Not available with an access token.');
        }
    }

    /**
     * The GraphQL Date scalar hydrates to Carbon; DTOs want a Y-m-d string. Falls back to the shared
     * DateHelper for any string input, then to the raw value if it can't be parsed.
     */
    protected function normalizeDate(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return DateHelper::normalizeDate((string) $value) ?? (string) $value;
    }
}
