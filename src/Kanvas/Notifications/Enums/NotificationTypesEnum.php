<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Enums;

enum NotificationTypesEnum: string
{
    case NEW_FOLLOWER = 'new-follower';
    case MARKETING = 'marketing';
}
