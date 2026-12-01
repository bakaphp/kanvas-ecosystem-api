<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Support\Enums;

/**
 * What a person does to the lines of a document that is still open to change: a customer PO being reviewed, a
 * quote not yet accepted.
 */
enum LineOperationEnum: string
{
    case ADD = 'add';
    case UPDATE = 'update';
    case REMOVE = 'remove';
}
