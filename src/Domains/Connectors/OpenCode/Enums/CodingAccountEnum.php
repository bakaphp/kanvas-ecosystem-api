<?php

declare(strict_types=1);

namespace Kanvas\Connectors\OpenCode\Enums;

/**
 * What an agent codes on when it is not an API key.
 */
enum CodingAccountEnum: string
{
    /** Signed in on the agent's own machine; Kanvas never holds the login. */
    case CHATGPT = 'chatgpt';
}
