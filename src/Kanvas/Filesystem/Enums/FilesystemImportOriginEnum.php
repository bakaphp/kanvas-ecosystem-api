<?php

declare(strict_types=1);

namespace Kanvas\Filesystem\Enums;

enum FilesystemImportOriginEnum: string
{
    case UPLOAD = 'upload';
    case SCHEDULED = 'scheduled';
    case API = 'api';
    case INLINE = 'inline';
}
