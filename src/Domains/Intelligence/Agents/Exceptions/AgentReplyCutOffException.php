<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Exceptions;

use RuntimeException;

/**
 * The model reached its output limit before it wrote any text, so the turn has no reply. Saved as one,
 * it is an empty message the chat cannot show and the person cannot tell from a turn still running.
 */
class AgentReplyCutOffException extends RuntimeException
{
    public function __construct(string $stopReason, ?int $outputTokens)
    {
        parent::__construct(sprintf(
            'The model stopped at its output limit (%s) after %s output tokens, before writing a reply.',
            $stopReason,
            $outputTokens ?? 'an unknown number of',
        ));
    }
}
