<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Enums;

/**
 * How a turn that left no reply ended, as `turn_status` on the question it was for. A question with
 * neither a reply nor this is still being answered.
 */
enum AgentTurnStatusEnum: string
{
    case STOPPED = 'stopped';
    case FAILED = 'failed';
}
