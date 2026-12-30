<?php

declare(strict_types=1);

namespace Kanvas\Auth\Enums;

enum PasswordResetChannelEnum: string
{
    case SMS = 'SMS';
    case EMAIL = 'EMAIL';
}
