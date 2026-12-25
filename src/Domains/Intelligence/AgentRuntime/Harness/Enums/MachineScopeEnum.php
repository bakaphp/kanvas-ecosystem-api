<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Enums;

/**
 * Who may be given work on a machine. A personal machine is someone's own computer, enrolled by
 * logging in: it is never picked as "any machine of the company", only when an agent is pinned to it.
 */
enum MachineScopeEnum: string
{
    case COMPANY = 'company';
    case PERSONAL = 'personal';
}
