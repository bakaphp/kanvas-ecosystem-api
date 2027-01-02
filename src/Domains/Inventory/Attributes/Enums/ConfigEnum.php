<?php

declare(strict_types=1);

namespace Kanvas\Inventory\Attributes\Enums;

enum ConfigEnum: string
{
    case DEFAULT_VARIANT_ATTRIBUTE = 'DEFAULT_VARIANT_ATTRIBUTE';
    case SENSITIVE_ATTRIBUTE_SLUGS = 'inventory_sensitive_attribute_slugs';
}
