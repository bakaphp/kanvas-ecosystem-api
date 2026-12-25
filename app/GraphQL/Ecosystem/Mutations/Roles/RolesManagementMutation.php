<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Mutations\Roles;

use Baka\Contracts\AppInterface;
use Baka\Support\Str;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use Kanvas\AccessControlList\Actions\AssignRoleAction;
use Kanvas\AccessControlList\Actions\BulkAllowRoleToPermissionAction;
use Kanvas\AccessControlList\Actions\CreateRoleAction;
use Kanvas\AccessControlList\Actions\UpdateRoleAction;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\AccessControlList\Models\ModulePermission;
use Kanvas\AccessControlList\Models\Role as KanvasRole;
use Kanvas\AccessControlList\Repositories\RolesRepository;
use Kanvas\AccessControlList\Support\RoleChangeGuard;
use Kanvas\AccessControlList\Templates\ModulesRepositories;
use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ValidationException;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Repositories\UsersRepository;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Silber\Bouncer\Database\Role as SilberRole;

class RolesManagementMutation
{
    /**
     * assignRoleToUser.
     */
    public function assignRoleToUser(mixed $rootValue, array $request): bool
    {
        $auth = auth()->user();
        $company = $auth->getCurrentCompany();
        $app = app(Apps::class);

        if ($auth->isAppOwner()) {
            $user = UsersRepository::getUserOfAppById((int) $request['userId'], $app);
        } else {
            $user = UsersRepository::getUserOfCompanyById($company, (int) $request['userId']);
        }

        $newRoleIds = is_array($request['roleIds']) ? $request['roleIds'] : [$request['roleIds']];
        $newRoleIds = array_map('intval', $newRoleIds);

        if ($auth->getId() === $user->getId()) {
            $currentRoles = $this->getCurrentUserAppRoles($user, $app);
            $hasOwnerRole = $currentRoles->contains(function ($role) {
                return $role->name === RolesEnums::OWNER->value;
            });

            if ($hasOwnerRole) {
                $newRoles = SilberRole::whereIn('id', $newRoleIds)->get();
                $newRolesHaveOwner = $newRoles->contains(function ($role) {
                    return $role->name === RolesEnums::OWNER->value;
                });

                if (! $newRolesHaveOwner) {
                    throw new AuthorizationException('You cannot remove your own Owner role');
                }
            }
        }

        foreach ($newRoleIds as $roleId) {
            $role = RolesRepository::getByMixedParamFromCompany(param: $roleId, app: $app);
            RoleChangeGuard::assertCanChange($auth, $user, $role->name, $app);
        }

        foreach ($this->getCurrentUserAppRoles($user, $app) as $currentRole) {
            if (! in_array((int) $currentRole->id, $newRoleIds, true)) {
                RoleChangeGuard::assertCanChange($auth, $user, $currentRole->name, $app);
            }
        }

        $this->syncRolesEfficiently($user, $app, $newRoleIds);

        foreach ($request['roleIds'] as $roleId) {
            $this->assignRoleAction($user, $app, (int) $roleId);
        }

        return true;
    }

    /**
     * removeRoleFromUser.
     */
    public function removeRoleFromUser(mixed $rootValue, array $request): bool
    {
        $auth = auth()->user();
        $company = $auth->getCurrentCompany();
        $userId = (int) $request['userId'];
        $app = app(Apps::class);

        $role = RolesRepository::getByMixedParamFromCompany(
            param: $request['role'],
            app: $app
        );

        if ($auth->isOwnerOf($app)) {
            $user = UsersRepository::getUserOfAppById($userId, $app);
        } else {
            $user = UsersRepository::getUserOfCompanyById($company, $userId);
        }

        RoleChangeGuard::assertCanChange($auth, $user, $role->name, $app);

        if ($role->name === RolesEnums::OWNER->value && $auth->getId() === $user->getId()) {
            throw new AuthorizationException('You cannot remove your own Owner role');
        }

        $user->retract($role->name);
        Bouncer::refreshFor($user);

        return true;
    }

    public function givePermissionToRole(mixed $rootValue, array $request): bool
    {
        $app = app(Apps::class);
        $role = RolesRepository::getByMixedParamFromCompany(param: $request['role'], app: $app);
        RoleChangeGuard::assertCanEditRole(auth()->user(), $role->name, $app);
        $systemModule = SystemModulesRepository::getByModelName($request['systemModule'], $app);
        Bouncer::allow($role->name)->to($request['permission'], $systemModule->model_name);

        return true;
    }

    public function removePermissionToRole(mixed $rootValue, array $request): bool
    {
        $app = app(Apps::class);
        $role = RolesRepository::getByMixedParamFromCompany(param: $request['role'], app: $app);
        RoleChangeGuard::assertCanEditRole(auth()->user(), $role->name, $app);
        $systemModule = SystemModulesRepository::getByModelName($request['systemModule'], $app);
        Bouncer::disallow($role->name)->to($request['permission'], $systemModule->model_name);

        return true;
    }

    /**
     * givePermissionToUser.
     */
    public function givePermissionToUser(mixed $rootValue, array $request): bool
    {
        $auth = auth()->user();
        $company = $auth->getCurrentCompany();
        $userId = (int) $request['userId'];
        $app = app(Apps::class);

        if ($auth->isAppOwner()) {
            $user = UsersRepository::getUserOfAppById($userId, $app);
        } else {
            $user = UsersRepository::getUserOfCompanyById($company, $userId);
        }
        $permission = Str::simpleSlug($request['permission']);
        RoleChangeGuard::assertCanGrantPermission(
            $auth,
            $user,
            $permission,
            $app
        );
        Bouncer::scope()->onceTo(RolesEnums::getScope($app), function () use ($user, $permission): void {
            Bouncer::allow($user)->to($permission);
            Bouncer::refreshFor($user);
        });

        return true;
    }

    /**
     * removePermissionToUser.
     */
    public function removePermissionToUser(mixed $rootValue, array $request): bool
    {
        $auth = auth()->user();
        $company = $auth->getCurrentCompany();
        $userId = (int) $request['userId'];
        $app = app(Apps::class);

        if ($auth->isAppOwner()) {
            $user = UsersRepository::getUserOfAppById($userId, $app);
        } else {
            $user = UsersRepository::getUserOfCompanyById($company, $userId);
        }

        RoleChangeGuard::assertCanRemovePermission($auth, $user, $app);
        // givePermissionToUser() stores the slug; one granted elsewhere keeps its own name.
        $permissions = array_unique([$request['permission'], Str::simpleSlug($request['permission'])]);
        Bouncer::scope()->onceTo(RolesEnums::getScope($app), function () use ($user, $permissions): void {
            Bouncer::disallow($user)->to($permissions);
            Bouncer::refreshFor($user);
        });

        return true;
    }

    /**
     * createRole.
     */
    public function createRole(mixed $rootValue, array $request): SilberRole
    {
        $user = auth()->user();
        $input = $request['input'];
        if (! $user->isAdmin()) {
            throw new AuthorizationException('You are not allowed to perform this action');
        }

        if (RolesEnums::isEnumValue($input['name'])) {
            throw new ValidationException('You are not allowed to create system roles');
        }

        $template = ! empty($input['template_id'])
            ? RolesRepository::getByIdFromCompany((int) $input['template_id'], app: app(Apps::class))
            : null;

        $role = new CreateRoleAction(
            $input['name'],
            $input['title'] ?? null
        );

        $role = $role->execute(auth()->user()->getCurrentCompany());
        $permissions = $input['permissions'];
        new BulkAllowRoleToPermissionAction(
            app(Apps::class),
            $role,
            $permissions,
            $template
        )->execute();

        return KanvasRole::find($role->id);
    }

    /**
     * updateRole.
     */
    public function updateRole(mixed $rootValue, array $request): SilberRole
    {
        $user = auth()->user();

        if (! $user->isAdmin()) {
            throw new AuthorizationException('You are not allowed to perform this action');
        }
        $input = $request['input'];
        $app = app(Apps::class);
        $existingRole = RolesRepository::getByMixedParamFromCompany(param: (int) $request['id'], app: $app);
        RoleChangeGuard::assertCanEditRole($user, $existingRole->name, $app);
        RoleChangeGuard::assertCanEditRole($user, (string) ($input['name'] ?? ''), $app);

        $role = new UpdateRoleAction(
            (int) $request['id'],
            $input['name'] ?? null,
            $input['title'] ?? null
        );
        $permissions = RolesRepository::getPermissions($existingRole);
        $role = $role->execute(auth()->user()->getCurrentCompany());

        foreach ($permissions as $permission) {
            if ($permission->entity_type === null) {
                continue;
            }

            Bouncer::disallow($role->name)->to(
                $permission->name,
                $permission->entity_type
            );
        }

        $modulePermissionNames = ModulesRepositories::getAllModulePermissionNames();
        foreach ($modulePermissionNames as $modulePermission) {
            Bouncer::disallow($role->name)->to($modulePermission);
        }

        $permissions = $input['permissions'];
        new BulkAllowRoleToPermissionAction(
            app(Apps::class),
            $role,
            $permissions
        )->execute();

        Bouncer::refreshFor($user);

        return KanvasRole::find($role->id);
    }

    public function deleteRole(mixed $rootValue, array $request): bool
    {
        $user = auth()->user();

        if (! $user->isAdmin()) {
            throw new AuthorizationException('You are not allowed to perform this action');
        }

        $role = RolesRepository::getByIdFromCompany((int) $request['id'], app: app(Apps::class));

        if (RolesEnums::isEnumValue($role->name)) {
            throw new AuthorizationException('You are not allowed to delete system roles');
        }

        return $role->delete();
    }

    private function assignRoleAction(Users $user, Apps $app, Int $roleId): void
    {
        $role = RolesRepository::getByMixedParamFromCompany(
            param: $roleId,
            app: $app
        );

        $assign = new AssignRoleAction(
            $user,
            $role
        );

        $assign->execute();
    }

    private function removeRoleAction(Users $user, AppInterface $app, int $roleId): void
    {
        $role = SilberRole::find($roleId);
        if (! $role) {
            return;
        }

        $auth = auth()->user();
        if ($role->name === RolesEnums::OWNER->value && $auth->getId() === $user->getId()) {
            throw new AuthorizationException('You cannot remove your own Owner role');
        }

        Bouncer::retract($role->name)->from($user);

        try {
            if ($user instanceof Users) {
                $profile = $user->getAppProfile($app);
                if ($profile->user_role == $roleId) {
                    $remainingRoles = $this->getCurrentUserAppRoles($user, $app);
                    $newPrimaryRole = $remainingRoles->first();

                    $profile->update([
                        'user_role' => $newPrimaryRole ? $newPrimaryRole->id : null,
                    ]);
                }
            }
        } catch (Exception $e) {
            throw new Exception($e->getMessage());
        }

        Bouncer::refreshFor($user);
    }

    private function syncRolesEfficiently(Users $user, Apps $app, array $newRoleIds): void
    {
        $currentRoles = $this->getCurrentUserAppRoles($user, $app);
        $currentRoleIds = $currentRoles->pluck('id')->map('intval')->toArray();

        $rolesToRemove = array_diff($currentRoleIds, $newRoleIds);
        $rolesToAdd = array_diff($newRoleIds, $currentRoleIds);

        foreach ($rolesToRemove as $roleId) {
            $this->removeRoleAction($user, $app, $roleId);
        }

        foreach ($rolesToAdd as $roleId) {
            $this->assignRoleAction($user, $app, $roleId);
        }
    }

    public function giveModulePermissionToRole(mixed $rootValue, array $request): bool
    {
        $role = RolesRepository::getByMixedParamFromCompany(
            param: $request['role'],
            app: app(Apps::class)
        );
        RoleChangeGuard::assertCanEditRole(auth()->user(), $role->name, app(Apps::class));

        // Create compound permission name: e.g., 'view-module-inventory'
        $compoundPermission = ModulePermission::getPermissionName(
            (int) $request['moduleId'],
            $request['permission']
        );
        Bouncer::allow($role->name)->to($compoundPermission);

        return true;
    }

    public function removeModulePermissionFromRole(mixed $rootValue, array $request): bool
    {
        $role = RolesRepository::getByMixedParamFromCompany(
            param: $request['role'],
            app: app(Apps::class)
        );
        RoleChangeGuard::assertCanEditRole(auth()->user(), $role->name, app(Apps::class));

        // Create compound permission name: e.g., 'view-module-inventory'
        $compoundPermission = ModulePermission::getPermissionName(
            (int) $request['moduleId'],
            $request['permission']
        );
        Bouncer::disallow($role->name)->to($compoundPermission);

        return true;
    }

    private function getCurrentUserAppRoles(Users $user, Apps $app): Collection
    {
        $allUserRoles = $user->getRoles();
        $appScope = RolesEnums::getScope($app);

        return SilberRole::whereIn('name', $allUserRoles)
                ->where('scope', $appScope)
                ->get();
    }
}
