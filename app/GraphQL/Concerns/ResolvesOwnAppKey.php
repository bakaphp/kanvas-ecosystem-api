<?php

declare(strict_types=1);

namespace App\GraphQL\Concerns;

use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;

trait ResolvesOwnAppKey
{
    use ResolvesActingContext;

    /**
     * The signed-in person's key in an app. Their own sign-in is what reaches it: neither a key nor an
     * access token does.
     */
    protected function ownAppKey(string $appUuid): AppKey
    {
        if (empty(request()->bearerToken()) || $this->actingThroughAccessToken()) {
            throw new AuthorizationException('Sign in to open this app.');
        }

        /** @var Apps|null $app */
        $app = $this->signInReaches($appUuid)
            ? Apps::query()->userAssociated()->where('apps.key', $appUuid)->first()
            : null;
        $appKey = $app?->getUserKeys()->first(fn (AppKey $key): bool => ! $key->hasExpired());

        if ($appKey === null) {
            throw new AuthorizationException('You do not have access to this app.');
        }

        return $appKey;
    }

    /**
     * Passwords are per app, so a sign-in counts for its own app. The platform app, where people sign in
     * to the console, is the one that opens the others.
     */
    private function signInReaches(string $appUuid): bool
    {
        return in_array(app(Apps::class)->key, [$appUuid, config('kanvas.app.id')], true);
    }
}
