<?php

declare(strict_types=1);

namespace Kanvas\Auth\Services;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\Support\PasswordResetToken;
use Kanvas\Enums\AppEnums;
use Kanvas\Enums\AppSettingsEnums;
use Kanvas\Exceptions\ModelNotFoundException as ExceptionsModelNotFoundException;
use Kanvas\Notifications\Templates\ResetPassword;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;

class ForgotPassword
{
    protected Apps $app;

    public function __construct(?Apps $app = null)
    {
        $this->app = $app ?? app(Apps::class);
    }

    /**
     * The user behind an email or, when the app allows it, a displayname.
     */
    public function findUser(string $email): Users
    {
        $allowResetPasswordWithDisplayname = $this->app->get(
            (string) AppSettingsEnums::ALLOW_RESET_PASSWORD_WITH_DISPLAYNAME->getValue(),
        );

        if (! $allowResetPasswordWithDisplayname) {
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new ExceptionsModelNotFoundException('Email is not valid.');
            }
        }

        $query = UsersAssociatedApps::fromApp($this->app)
            ->notDeleted()
            ->where(
                'companies_id',
                AppEnums::GLOBAL_COMPANY_ID->getValue(),
            );

        // If allowed to reset with displayname, check both email and displayname
        if ($allowResetPasswordWithDisplayname) {
            $query->where(function ($subquery) use ($email) {
                $subquery->where('email', $email)
                        ->orWhere('displayname', $email);
            });
        } else {
            $query->where('email', $email);
        }

        $recoverUser = $query->firstOrFail()->user;

        if (! $recoverUser instanceof Users) {
            throw new ExceptionsModelNotFoundException('No user found with the given email.');
        }

        return $recoverUser;
    }

    /**
     * Send email forgot password.
     */
    public function forgot(string $email): Users
    {
        $recoverUser = $this->findUser($email);
        $resetToken = $recoverUser->generateForgotHash($this->app);

        try {
            $resetPasswordTitle = $this->app->get((string) AppSettingsEnums::RESET_PASSWORD_EMAIL_SUBJECT->getValue()) ?? $this->app->name . ' - Reset your password';

            $recoverUser->notify(new ResetPassword(
                $recoverUser,
                [
                    'subject' => $resetPasswordTitle,
                    'app' => $this->app,
                    'reset_token' => $resetToken,
                ]
            ));
        } catch (ModelNotFoundException $e) {
        }

        return $recoverUser;
    }

    /**
     * Get user and update password to the new one.
     */
    public function reset(string $newPassword, string $hashKey): bool
    {
        $recoverUser = PasswordResetToken::isExpired($hashKey)
            ? null
            : UsersAssociatedApps::fromApp($this->app)
                ->notDeleted()
                ->where([
                    'companies_id' => AppEnums::GLOBAL_COMPANY_ID->getValue(),
                    'user_activation_forgot' => PasswordResetToken::hash($hashKey),
                ])->first();

        if ($recoverUser === null) {
            throw new ExceptionsModelNotFoundException('Password reset link has expired, request a new link.');
        }

        $user = $recoverUser->user()->firstOrFail();
        $user->resetPassword($newPassword, $this->app);
        AuthenticationService::logoutFromAllDevices($user, $this->app);

        return true;
    }
}
