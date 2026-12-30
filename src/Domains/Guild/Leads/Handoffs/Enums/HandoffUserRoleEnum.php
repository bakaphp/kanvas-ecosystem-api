<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Enums;

enum HandoffUserRoleEnum: string
{
    case OWNER = 'owner';
    case MANAGER = 'manager';
    case FOLLOWER = 'follower';
}
