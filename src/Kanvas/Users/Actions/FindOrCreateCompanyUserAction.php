<?php

declare(strict_types=1);

namespace Kanvas\Users\Actions;

use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\AccessControlList\Repositories\RolesRepository;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\Actions\CreateUserAction;
use Kanvas\Auth\DataTransferObject\RegisterInput;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Repositories\UsersRepository;

/**
 * A dealer's CRM staff by email: an existing user (from any company) is added to this company as a
 * User, a missing one is created when a password is given. Emails are global: a matched user not
 * added here would be mapped to a company they cannot open.
 */
final class FindOrCreateCompanyUserAction
{
    public function __construct(
        private readonly Apps $app,
        private readonly Companies $company,
        private readonly string $email,
        private readonly string $firstname,
        private readonly string $lastname,
    ) {
    }

    /**
     * Null when no user has the email and no password was given. A created user has
     * `wasRecentlyCreated` set.
     */
    public function execute(?string $passwordForNewUser): ?Users
    {
        try {
            $user = Users::getByEmail($this->email);
        } catch (ModelNotFoundException) {
            return $passwordForNewUser === null ? null : $this->create($passwordForNewUser);
        }

        if (! $this->belongsToCompanyApp($user)) {
            new AssignCompanyAction(
                $user,
                $this->branch(),
                RolesRepository::getByNameFromCompany(RolesEnums::USER->value, $this->company, $this->app),
                $this->app
            )->execute();
        }

        return $user;
    }

    /**
     * The REGISTERED workflow is disabled, but CreateUserAction still sends the app's welcome email
     * when SEND_WELCOME_EMAIL is on — that one carries no password.
     */
    private function create(string $password): Users
    {
        $registerInput = RegisterInput::fromArray(
            [
                'firstname' => $this->firstname,
                'lastname' => $this->lastname,
                'displayname' => trim($this->firstname . ' ' . $this->lastname) ?: $this->email,
                'email' => $this->email,
                'password' => $password,
                'role_ids' => [RolesEnums::USER->value],
            ],
            $this->branch(),
            $this->app
        );

        $action = new CreateUserAction($registerInput, $this->app);
        $action->disableWorkflow();

        return $action->execute();
    }

    /**
     * Company membership alone is not enough: the login and the role live on the app association.
     * AssignCompanyAction is idempotent, so a half-finished earlier assignment is completed here.
     */
    private function belongsToCompanyApp(Users $user): bool
    {
        try {
            UsersRepository::belongsToThisApp($user, $this->app, $this->company);

            return true;
        } catch (ModelNotFoundException) {
            return false;
        }
    }

    private function branch(): CompaniesBranches
    {
        /** @var CompaniesBranches */
        return $this->company->defaultBranch()->firstOrFail();
    }
}
