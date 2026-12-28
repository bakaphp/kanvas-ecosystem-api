<?php

declare(strict_types=1);

namespace Kanvas\Inventory\Products\Enums;

enum ConfigurationEnum: string
{
    case OWNER_ONLY_WRITES = 'products_owner_only_writes';
}
