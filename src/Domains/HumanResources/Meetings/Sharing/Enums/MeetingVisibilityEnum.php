<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Sharing\Enums;

enum MeetingVisibilityEnum: string
{
    case PRIVATE = 'private';
    case SHARED = 'shared';
    case COMPANY = 'company';
}
