<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Events\Enums;

enum MeetingStatusChangeEnum: string
{
    case STATUS = 'status';
    case NOTES_READY = 'notes_ready';
}
