<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Enums;

enum McpAsyncJobStatusEnum: string
{
    case AWAITING_APPROVAL = 'awaiting_approval';
    case DECLINED = 'declined';
    case RUNNING = 'running';
    case COMPLETED = 'completed';
    case FAILED = 'failed';
    case TIMED_OUT = 'timed_out';
}
