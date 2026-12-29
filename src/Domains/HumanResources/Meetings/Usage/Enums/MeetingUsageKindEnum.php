<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Usage\Enums;

enum MeetingUsageKindEnum: string
{
    case TRANSCRIPT = 'transcript';
    case NOTES = 'notes';
}
