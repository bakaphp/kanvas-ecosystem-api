<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Exceptions;

use RuntimeException;

/**
 * A structured answer that stopped at its output limit holds only the fields complete by then, with no error.
 */
class StructuredReadCutOffException extends RuntimeException
{
    public function __construct(int $maxOutputTokens, public readonly string $reasonCode = 'output_limit')
    {
        if ($maxOutputTokens === 0) {
            parent::__construct($reasonCode);

            return;
        }

        parent::__construct(
            "The answer was cut off at the output limit of {$maxOutputTokens} tokens: "
            . 'the document is too long to read in one call.'
        );
    }
}
