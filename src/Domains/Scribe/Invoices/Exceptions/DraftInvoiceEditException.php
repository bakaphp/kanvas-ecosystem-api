<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Invoices\Exceptions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Invoices\Enums\DraftInvoiceEditRefusalEnum;

/**
 * A draft invoice was not edited. The message is for the person; the refusal says which case it was.
 */
class DraftInvoiceEditException extends ValidationException
{
    public function __construct(
        public readonly DraftInvoiceEditRefusalEnum $refusal,
        string $message,
    ) {
        parent::__construct($message);
    }
}
