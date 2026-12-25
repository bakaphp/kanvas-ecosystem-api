<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Concerns;

use Illuminate\Database\Eloquent\Model;
use Kanvas\Approvals\Services\CompanyAuthorityService;
use Kanvas\Companies\Models\Companies;

/**
 * A company's custom fields are its settings, which connectors read: only its owner or an admin changes them,
 * and everyone else reads the public ones.
 */
trait ScopesCompanySettings
{
    protected function assertMayChangeFields(Model $entity): void
    {
        if ($entity instanceof Companies) {
            CompanyAuthorityService::assertOwnerOrAdmin($entity, auth()->user(), 'change its settings');
        }
    }

    protected function readField(Model $entity, string $name): mixed
    {
        if ($this->readsPublicOnly($entity)) {
            return $this->readFields($entity)[$name] ?? null;
        }

        return method_exists($entity, 'get') ? $entity->get($name) : null;
    }

    protected function readFields(Model $entity): array
    {
        if ($this->readsPublicOnly($entity)) {
            return $entity->getAllSettings(onlyPublicSettings: true);
        }

        return method_exists($entity, 'getAll') ? $entity->getAll() : [];
    }

    private function readsPublicOnly(Model $entity): bool
    {
        return $entity instanceof Companies
            && CompanyAuthorityService::authorityOf($entity, auth()->user()) === null;
    }
}
