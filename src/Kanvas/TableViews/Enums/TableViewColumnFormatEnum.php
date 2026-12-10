<?php

declare(strict_types=1);

namespace Kanvas\TableViews\Enums;

enum TableViewColumnFormatEnum: string
{
    case TEXT = 'text';
    case NUMBER = 'number';
    case MONEY = 'money';
    case DATE = 'date';
    case BOOLEAN = 'boolean';
}
