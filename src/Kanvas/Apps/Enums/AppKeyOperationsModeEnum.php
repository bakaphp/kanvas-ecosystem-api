<?php

declare(strict_types=1);

namespace Kanvas\Apps\Enums;

enum AppKeyOperationsModeEnum: string
{
    case OPEN = 'open';
    case RECORD = 'record';
    case ENFORCE = 'enforce';
}
