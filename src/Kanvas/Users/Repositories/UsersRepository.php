<?php

declare(strict_types=1);

namespace Kanvas\Users\Repositories;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\AccessControlList\Repositories\RolesRepository;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Enums\AppEnums;
use Kanvas\Enums\StateEnums;
use Kanvas\Exceptions\ModelNotFoundException as ExceptionsModelNotFoundException;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;
use Kanvas\Users\Models\UsersAssociatedCompanies;

class UsersRepository
{
    /**
     * findUsersByIds
     * @psalm-suppress MixedReturnStatement
     */
    public static function findUsersByArray(
        array $users,
        AppInterface $app,
        ?CompanyInterface $company = null
    ): Collection {
        return Users::select('users.*')
            ->join('users_associated_apps', 'users_associated_apps.users_id', 'users.id')
            ->where('users_associated_apps.apps_id', $app->id)
            ->when($company, function ($query, $company) {
                $query->where('users_associated_apps.companies_id', $company->getKey());
            })
            ->whereIn('users.id', $users)
            ->groupBy('users.id')
            ->get();
    }

    /**
     * Get the user by id.
     */
    public static function getById(int $id, int $companiesId): Users
    {
        return self::getUserOfCompanyById(
            Companies::getById($companiesId),
            $id
        );
    }

    /**
     * Get the user by email.
     * @psalm-suppress MixedReturnStatement
     */
    public static function getByEmail(string $email): Users
    {
        return Users::where('email', $email)
                ->firstOrFail();
    }

    public static function getUserOfAppByEmail(string $email, ?AppInterface $app = null): Users
    {
        return Users::select('users.*')
            ->join('users_associated_apps', 'users_associated_apps.users_id', 'users.id')
            ->where('users_associated_apps.apps_id', $app->getId())
            ->where('users.email', $email)
            ->where('users_associated_apps.is_deleted', StateEnums::NO->getValue())
            ->firstOrFail();
    }

    /**
     * Get the user if he exist in the current company.
     * @psalm-suppress MixedReturnStatement
     */
    public static function getUserOfCompanyById(CompanyInterface $company, int $id): Users
    {
        try {
            return Users::select('users.*')
                ->join('users_associated_company', 'users_associated_company.users_id', 'users.id')
                ->where('users_associated_company.companies_id', $company->getKey())
                ->where('users.id', $id)
                ->firstOrFail();
        } catch (ModelNotFoundException) {
            throw new ExceptionsModelNotFoundException(
                'User not found'
            );
        }
    }

    /**
     * Get the user if he exist in the current app.
     * @psalm-suppress MixedReturnStatement
     */
    public static function getUserOfAppById(int $id, ?AppInterface $app = null): Users
    {
        $app = $app ?? app(Apps::class);

        return Users::select('users.*')
            ->join('users_associated_apps', 'users_associated_apps.users_id', 'users.id')
            ->where('users_associated_apps.apps_id', $app->getId())
            ->where('users.id', $id)
            ->firstOrFail();
    }

    public static function getUsersByDaysCreated(int $days, ?AppInterface $app = null): Collection
    {
        $app = $app ?? app(Apps::class);

        return Users::join('users_associated_apps', 'users_associated_apps.users_id', '=', 'users.id')
            ->whereRaw('DATEDIFF(CURDATE(), users_associated_apps.created_at) = ?', [$days])
            ->select('users.*')
            ->groupBy('users.id')
            ->get();
    }

    /**
     * getAll.
     * @psalm-suppress MixedReturnStatement
     */
    public static function getAll(int $companiesId): Collection
    {
        return Users::select('users.*')
            ->join('users_associated_company', 'users_associated_company.users_id', 'users.id')
            ->where('users_associated_company.companies_id', $companiesId)
            ->whereNot('users.id', auth()->user()->id)
            ->select('users.*')
            ->get();
    }

    /**
     * User belongs / has permission in this company.
     * @psalm-suppress MixedReturnStatement
     * @throws ExceptionsModelNotFoundException
     */
    public static function belongsToCompany(
        Users|UserInterface $user,
        CompanyInterface $company
    ): UsersAssociatedCompanies {
        if ($user->isAppOwner()) {
            return new UsersAssociatedCompanies();
        }

        try {
            return UsersAssociatedCompanies::where('users_id', $user->getKey())
                ->where('companies_id', $company->getKey())
                ->where('is_deleted', StateEnums::NO->getValue())
                ->firstOrFail();
        } catch (ModelNotFoundException) {
            throw new ExceptionsModelNotFoundException(
                'User doesn\'t belong to this company ' . $company->uuid . ' , talk to the Admin'
            );
        }
    }

    /**
     * User belongs / has permission in this company.
     * @psalm-suppress MixedReturnStatement
     * @throws ExceptionsModelNotFoundException
     */
    public static function belongsToCompanyBranch(
        Users|UserInterface $user,
        CompanyInterface $company,
        CompaniesBranches $branch
    ): UsersAssociatedCompanies {
        if ($user->isAppOwner()) {
            return new UsersAssociatedCompanies();
        }

        try {
            return UsersAssociatedCompanies::where('users_id', $user->getKey())
                ->where('companies_id', $company->getKey())
                ->where('companies_branches_id', $branch->getKey())
                ->where('is_deleted', StateEnums::NO->getValue())
                ->firstOrFail();
        } catch (ModelNotFoundException) {
            throw new ExceptionsModelNotFoundException(
                'User doesn\'t belong to this company ' . $company->uuid . ' , talk to the Admin'
            );
        }
    }

    /**
     * User associated to this company on the current app.
     * @psalm-suppress MixedReturnStatement
     * @throws ExceptionsModelNotFoundException
     */
    public static function belongsToThisApp(
        Users|UserInterface $user,
        Apps $app,
        ?CompanyInterface $company = null
    ): UsersAssociatedApps {
        try {
            $query = UsersAssociatedApps::where('users_id', $user->getKey())
                ->where('apps_id', $app->getKey())
                ->where('is_deleted', StateEnums::NO->getValue())
                ->when($company, function ($query, $company) {
                    $query->where('companies_id', $company->getKey());
                });

            return $query->firstOrFail();
        } catch (ModelNotFoundException) {
            throw new ExceptionsModelNotFoundException(
                'User doesn\'t belong to this app ' . $app->name . ', talk to the Admin'
            );
        }
    }

    /**
     * An app owner works in every company of the app, anyone else in the companies they belong to.
     */
    public static function worksInCompany(
        Users $user,
        ?Apps $app,
        ?CompanyInterface $company
    ): bool {
        if ($app === null || $company === null) {
            return false;
        }

        if ($user->isOwnerOf($app)) {
            return true;
        }

        try {
            self::belongsToThisApp($user, $app, $company);
        } catch (ExceptionsModelNotFoundException) {
            return false;
        }

        return true;
    }

    /**
     * Is this user owner of the app?
     * @psalm-suppress MixedReturnStatement
     * @throws ExceptionsModelNotFoundException
     */
    public static function userOwnsThisApp(Users|UserInterface $user, Apps $app): UsersAssociatedApps
    {
        try {
            //for now user who own / created the app have global company id assign the them
            return UsersAssociatedApps::where('users_id', $user->getKey())
                ->where('apps_id', $app->getKey())
                ->where('companies_id', AppEnums::GLOBAL_COMPANY_ID->getValue())
                ->where('is_deleted', StateEnums::NO->getValue())
                ->firstOrFail();
        } catch (ModelNotFoundException) {
            throw new ExceptionsModelNotFoundException(
                'User doesn\'t own this app ' . $app->uuid . ' , talk to the Admin'
            );
        }
    }

    public static function getAppUserByRole(AppInterface $app, string $roleName): Builder
    {
        $roleScope = RolesEnums::getScope($app);
        $role = RolesRepository::getByNameFromCompany(
            name: $roleName,
            app: $app
        );

        return Users::select('users.*')
            ->join('users_associated_apps', 'users_associated_apps.users_id', '=', 'users.id')
            ->join('assigned_roles', 'assigned_roles.entity_id', '=', 'users.id')
            ->where('users_associated_apps.apps_id', $app->getId())
            ->where('users_associated_apps.companies_id', AppEnums::GLOBAL_COMPANY_ID->getValue())
            ->where('assigned_roles.entity_type', Users::class)
            ->where('assigned_roles.scope', $roleScope)
            ->where('assigned_roles.role_id', $role->id);
    }

    public static function getCompanyAppUserByRole(
        CompanyInterface $company,
        AppInterface $app,
        string $roleName
    ): Builder {
        $roleScope = RolesEnums::getScope($app);
        $role = RolesRepository::getByNameFromCompany(
            name: $roleName,
            app: $app
        );

        return Users::select('users.*')
            ->join('users_associated_apps', 'users_associated_apps.users_id', '=', 'users.id')
            ->join('assigned_roles', 'assigned_roles.entity_id', '=', 'users.id')
            ->where('users_associated_apps.apps_id', $app->getId())
            ->where('users_associated_apps.companies_id', $company->getId())
            ->where('assigned_roles.entity_type', Users::class)
            ->where('assigned_roles.scope', $roleScope)
            ->where('assigned_roles.role_id', $role->id);
    }

    /**
     * Role holders a company report can actually be emailed to. Roles are app-wide, so only the
     * company membership row says whether the user still belongs here; a removed, deactivated or
     * banned member must not keep receiving the company's numbers.
     *
     * @throws ModelNotFoundException when the role was never created for the app
     */
    public static function getActiveCompanyAppUsersByRole(
        CompanyInterface $company,
        AppInterface $app,
        string $roleName
    ): Builder {
        $members = self::getCompanyAppUserByRole($company, $app, $roleName);

        return self::activeMembership($members, 'users_associated_apps')
            ->notDeleted()
            ->whereNotNull('users.email')
            ->where('users.email', '!=', '');
    }

    /**
     * Active members of the company in the app whose phone or cell phone is one of `$phoneDigits`,
     * compared on digits only (pass Str::phoneSearchTerms()). Several people can share a number,
     * so callers decide what a second match means. Membership is read first and on its own:
     * users_associated_apps is on the ecosystem connection and users on the default one, which are
     * separate databases where they aren't the same server (tests among them), so no join.
     *
     * @param list<string> $phoneDigits
     */
    public static function getActiveCompanyAppUsersByPhone(
        CompanyInterface $company,
        AppInterface $app,
        array $phoneDigits
    ): Builder {
        return self::getActiveCompanyAppUsers($company, $app)
            ->where(function (Builder $query) use ($phoneDigits) {
                foreach ($phoneDigits as $digits) {
                    $query->orWhereRaw("REGEXP_REPLACE(cell_phone_number, '[^0-9]', '') = ?", [$digits])
                        ->orWhereRaw("REGEXP_REPLACE(phone_number, '[^0-9]', '') = ?", [$digits]);
                }
            });
    }

    /**
     * Every active member of the company in the app (active, not banned, not deleted), the same
     * membership the staff caller check uses. Membership is read first and on its own, for the
     * reason given on getActiveCompanyAppUsersByPhone().
     */
    public static function getActiveCompanyAppUsers(CompanyInterface $company, AppInterface $app): Builder
    {
        $memberIds = self::activeMembership(UsersAssociatedApps::query(), 'users_associated_apps')
            ->where('apps_id', $app->getId())
            ->where('companies_id', $company->getId())
            ->pluck('users_id')
            ->all();

        return Users::query()
            ->whereKey($memberIds)
            ->notDeleted();
    }

    /**
     * Membership rows (on `$table`) that still count: not removed, active, not banned.
     */
    private static function activeMembership(Builder $query, string $table): Builder
    {
        return $query->where("{$table}.is_deleted", 0)
            ->where("{$table}.is_active", 1)
            ->where(
                fn (Builder $query) => $query->whereNull("{$table}.banned")
                    ->orWhere("{$table}.banned", 0)
            );
    }

    /**
     * @param array<int> $userIds
     * @return array<int> the users among `$userIds` who belong to more than one company of the app
     */
    public static function getMultiCompanyUserIds(array $userIds, AppInterface $app): array
    {
        if ($userIds === []) {
            return [];
        }

        return UsersAssociatedApps::query()
            ->whereIn('users_id', $userIds)
            ->where('apps_id', $app->getId())
            ->where('companies_id', '>', AppEnums::GLOBAL_COMPANY_ID->getValue())
            ->where('is_deleted', StateEnums::NO->getValue())
            ->groupBy('users_id')
            ->havingRaw('COUNT(DISTINCT companies_id) > 1')
            ->pluck('users_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
