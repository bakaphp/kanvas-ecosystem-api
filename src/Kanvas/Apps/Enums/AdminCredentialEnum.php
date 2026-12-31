<?php

declare(strict_types=1);

namespace Kanvas\Apps\Enums;

enum AdminCredentialEnum: string
{
    case LOGIN = 'login';
    case APP_KEY = 'app_key';
    case ACCESS_TOKEN = 'access_token';
}
