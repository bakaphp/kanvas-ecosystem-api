<?php

declare(strict_types=1);

namespace App\GraphQL\Event\Traits;

use Baka\Contracts\CompanyInterface;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Companies\Repositories\CompaniesRepository;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Repositories\UsersRepository;

trait ResolvesScheduleResource
{
    /**
     * Reads and bookings pass no company: a customer books resources of other companies in the app.
     * Changing the resource's own schedule must pass it.
     */
    private function getResource(
        string $resourceType,
        int|string $resourceId,
        ?CompanyInterface $company = null
    ): Model {
        $app = app(Apps::class);
        $entityClass = SystemModules::getSystemModuleNameSpaceBySlug($resourceType);

        return match ($entityClass) {
            Users::class => $this->getUserResource(Users::getById($resourceId), $app, $company),
            Companies::class, CompaniesBranches::class => $this->getCompanyResource(
                $entityClass::getById($resourceId),
                $app,
                $company
            ),
            default => $company !== null
                ? $entityClass::getByIdFromCompanyApp($resourceId, $company, $app)
                : $entityClass::getById($resourceId, $app),
        };
    }

    /**
     * The membership lookups also return deleted users, so the user comes from getById() first.
     */
    private function getUserResource(Users $user, Apps $app, ?CompanyInterface $company): Users
    {
        return $company !== null
            ? UsersRepository::getUserOfCompanyById($company, $user->getId())
            : UsersRepository::getUserOfAppById($user->getId(), $app);
    }

    /**
     * Companies and branches have no apps_id, so their fromApp scope filters nothing.
     */
    private function getCompanyResource(
        Companies|CompaniesBranches $resource,
        Apps $app,
        ?CompanyInterface $company
    ): Model {
        $owner = $resource instanceof CompaniesBranches ? $resource->company : $resource;

        if ($company !== null && $owner->getId() !== $company->getId()) {
            throw new ModelNotFoundException('Resource not found');
        }

        CompaniesRepository::hasAccessToThisApp($owner, $app);

        return $resource;
    }
}
