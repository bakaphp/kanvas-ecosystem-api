<?php

declare(strict_types=1);

namespace Kanvas\Templates\Enums;

enum EmailTemplateEnum: string
{
    case DEFAULT = 'default';
    case USER_INVITE = 'users-invite';
    case ADMIN_USER_INVITE = 'admin-users-invite';
    case ADMIN_USER_INVITE_EXISTING_USER = 'admin-users-invite-existing-user';
    case CHANGE_PASSWORD = 'change-password';
    case RESET_PASSWORD = 'reset-password';
    case RESET_PASSWORD_CODE = 'reset-password-code';
    case WELCOME = 'welcome';
    case EMAIL_VERIFICATION = 'email-verification';
    case BLANK = 'blank';
    case USER_CREDENTIALS = 'user-credentials';
}
