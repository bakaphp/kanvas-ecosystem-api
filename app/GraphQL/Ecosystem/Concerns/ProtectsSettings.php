<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Concerns;

use App\GraphQL\Concerns\ResolvesActingContext;
use Baka\Contracts\HashTableInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Approvals\Services\CompanyAuthorityService;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Users\Models\Users;

/**
 * The custom fields of a company or a user are its settings, which connectors read. On any other record they
 * stay open to the company's members.
 */
trait ProtectsSettings
{
    use ResolvesActingContext;

    protected function assertMayChangeSettings(Model $entity): void
    {
        $user = auth()->user();

        if ($entity instanceof Companies) {
            CompanyAuthorityService::assertOwnerOrAdmin($entity, $user, 'change its settings');
        }

        if (! $entity instanceof Users || $entity->getId() === $user->getId()) {
            return;
        }

        if (! $user->isAdmin()) {
            throw new AuthorizationException('Only an admin can change the settings of another user.');
        }

        $app = app(Apps::class);

        if ($entity->isOwnerOf($app) && ! $user->isOwnerOf($app)) {
            throw new AuthorizationException('Only an owner of this app can change the settings of an owner.');
        }
    }

    /**
     * A form shows a secret as empty, so saving the form untouched would erase it.
     *
     * @param array<string, mixed> $values by setting name
     */
    protected function assertMaySaveSecrets(Model $entity, array $values): void
    {
        $this->assertMayChangeSecrets($entity, ...array_map(strval(...), array_keys($values)));

        if (! $entity instanceof HashTableInterface) {
            return;
        }

        foreach ($values as $name => $value) {
            if ($value === '' && $entity->isSecret((string) $name)) {
                throw new ValidationException('This setting is secret: send its new value, or delete it.');
            }
        }
    }

    protected function assertMayChangeSecrets(Model $entity, string ...$names): void
    {
        if (! $entity instanceof HashTableInterface || $this->mayReadCredentials()) {
            return;
        }

        foreach ($names as $name) {
            if ($entity->isSecret($name)) {
                throw new AuthorizationException('Only a signed-in admin can change a secret setting.');
            }
        }
    }
}
