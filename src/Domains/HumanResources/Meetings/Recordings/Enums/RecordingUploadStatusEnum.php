<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Recordings\Enums;

enum RecordingUploadStatusEnum: string
{
    case OPEN = 'open';
    case ASSEMBLING = 'assembling';
    case COMPLETED = 'completed';
    case FAILED = 'failed';
}
