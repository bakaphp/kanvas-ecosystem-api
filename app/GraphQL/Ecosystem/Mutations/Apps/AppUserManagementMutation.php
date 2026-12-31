<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Mutations\Apps;

use App\GraphQL\Concerns\ResolvesActingContext;
use Baka\Support\Str;
use Baka\Validations\PasswordValidation;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\Actions\CreateUserAction;
use Kanvas\Auth\DataTransferObject\RegisterInput;
use Kanvas\Companies\Actions\DeactivateUserAction;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Companies\Repositories\CompaniesRepository;
use Kanvas\Enums\AppSettingsEnums;
use Kanvas\Users\Actions\SwitchCompanyBranchAction;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;
use Kanvas\Users\Repositories\UsersRepository;
use Kanvas\Users\Services\UserNotificationService;

class AppUserManagementMutation
{
    use ResolvesActingContext;

    /**
     * userUpdatePassword.
     */
    public function updatePassword(mixed $root, array $request): bool
    {
        $this->refuseAccessToken();

        $user = Users::getByUuid($request['uuid']);
        $app = app(Apps::class);
        UsersRepository::belongsToThisApp($user, $app);

        return $user->resetPassword($request['password'], $app, onlyThisApp: true);
    }

    public function updateEmail(mixed $root, array $request): bool
    {
        $this->refuseAccessToken();

        $user = Users::getByUuid($request['uuid']);
        $app = app(Apps::class);
        UsersRepository::belongsToThisApp($user, $app);

        return $user->updateEmail($request['email'], $app, onlyThisApp: true);
    }

    public function createUser(mixed $rootValue, array $request): Users
    {
        $user = auth()->user();
        $branch = $user->getCurrentBranch();
        $app = app(Apps::class);

        UsersRepository::belongsToThisApp($user, $app);

        if (! isset($request['data']['password'])) {
            $request['data']['password'] = Str::random(15);
        }

        /**
         * @todo remove this when we have the new UI , its ugly as F :D
         */
        $adminUserRegistrationAssignCurrentCompany = $app->get(AppSettingsEnums::ADMIN_USER_REGISTRATION_ASSIGN_CURRENT_COMPANY->getValue());
        $createCompany = $request['data']['create_company'] ?? false;
        $companyId = $request['data']['company_id'] ?? null;

        if ($companyId !== null && ! $createCompany) {
            $assignBranch = CompaniesBranches::query()->where('companies_id', $companyId)->firstOrFail();
            CompaniesRepository::hasAccessToThisApp($assignBranch->company, $app);
        } else {
            $assignCurrentUserBranch = $adminUserRegistrationAssignCurrentCompany ?? ! $createCompany;
            $assignBranch = $assignCurrentUserBranch ? $branch : null;
        }

        //validate
        PasswordValidation::validateArray($request['data'], $app);

        $data = RegisterInput::fromArray($request['data'], $assignBranch);
        $user = (new CreateUserAction($data))->execute();

        UserNotificationService::sendCreateUserEmail($app, $branch, $user, $request);

        return $user;
    }

    public function appDeleteUser(mixed $root, array $req): bool
    {
        $user = Users::find((int)$req['user_id']);
        $userAssociate = UsersRepository::belongsToThisApp($user, app(Apps::class));

        return $userAssociate->softDelete();
    }

    public function appDeActivateUser(mixed $root, array $req): bool
    {
        $user = Users::find((int)$req['user_id']);

        return new DeactivateUserAction($user, app(Apps::class))->execute();
    }

    public function appActivateUser(mixed $root, array $req): bool
    {
        $user = Users::find((int)$req['user_id']);

        return $user->getAppProfile(app(Apps::class))->active();
    }

    public function appSwitchUserCompanyBranch(mixed $root, array $req): bool
    {
        $app = app(Apps::class);
        $user = Users::getById((int) $req['user_id']);
        UsersRepository::belongsToThisApp($user, $app);

        return new SwitchCompanyBranchAction($user, (int) $req['company_branch_id'])->execute();
    }

    public function restoreDeletedUser(mixed $root, array $request): bool
    {
        $user = Users::find((int)$request['user_id']);
        $userAssociatedApp = UsersAssociatedApps::where('users_id', $user->getKey())
                            ->where('apps_id', app(Apps::class)->getKey())
                            ->firstOrFail();

        $userAssociatedApp->restoreRecord();

        //@todo if we delete a user , do cascade delete on all the user's data

        return true;
    }

    public function appResetUserPassword(mixed $root, array $request): bool
    {
        $this->refuseAccessToken();

        $user = Users::getByUuid($request['user_id']);
        $app = app(Apps::class);
        UsersRepository::belongsToThisApp($user, $app);

        return $user->resetPassword($request['password'], $app, onlyThisApp: true);
    }

    public function appUpdateUserDisplayname(mixed $root, array $request): bool
    {
        $user = Users::getById($request['user_id']);
        $app = app(Apps::class);
        UsersRepository::belongsToThisApp($user, $app);

        return $user->updateDisplayName($request['displayname'], $app);
    }
}
