<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Sharing\Enums;

enum MeetingListScopeEnum: string
{
    case MINE = 'mine';
    case SHARED_WITH_ME = 'shared_with_me';
    case COMPANY = 'company';
    case ALL = 'all';
}
