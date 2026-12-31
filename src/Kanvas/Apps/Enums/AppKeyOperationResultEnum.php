<?php

declare(strict_types=1);

namespace Kanvas\Apps\Enums;

/**
 * What the key's list did with an operation, not whether the operation then succeeded.
 */
enum AppKeyOperationResultEnum: string
{
    case ALLOWED = 'allowed';
    case WITHOUT_KEY = 'without_key';
    case REFUSED = 'refused';
}
