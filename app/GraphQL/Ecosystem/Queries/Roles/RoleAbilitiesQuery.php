<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Queries\Roles;

use Kanvas\AccessControlList\Repositories\RolesRepository;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Repositories\CompaniesRepository;
use Kanvas\Users\Repositories\UsersRepository;

class RoleAbilitiesQuery
{
    public function getAllAbilities(mixed $root, array $query): array
    {
        $company = auth()->user()->getCurrentCompany();

        if (! empty($query['companyId'])) {
            $company = CompaniesRepository::getById((int) $query['companyId']);
            CompaniesRepository::hasAccessToThisApp($company, app(Apps::class));
            CompaniesRepository::userMemberOfCompany($company, auth()->user());
        }

        $abilities = UsersRepository::getUserOfCompanyById(
            $company,
            (int)$query['userId']
        )->getAbilities();

        $mapAbilities = $abilities->map(function ($ability) {
            return $ability->name;
        });

        return $mapAbilities->all();
    }

    public function getAllAbilitiesByRoles(mixed $root, array $request): array
    {
        return RolesRepository::getMapAbilityInModules($request['role']);
    }
}
