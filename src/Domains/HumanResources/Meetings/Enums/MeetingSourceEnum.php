<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Enums;

/**
 * Where the recording came from. A label the client sets: nothing is fetched from Zoom or Teams.
 */
enum MeetingSourceEnum: string
{
    case EXTENSION = 'extension';
    case UPLOAD = 'upload';
    case ZOOM = 'zoom';
    case TEAMS = 'teams';
    case OTHER = 'other';
}
