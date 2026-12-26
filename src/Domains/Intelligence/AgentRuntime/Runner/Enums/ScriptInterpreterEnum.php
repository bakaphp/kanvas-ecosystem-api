<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Runner\Enums;

enum ScriptInterpreterEnum: string
{
    case BASH = 'bash';
    case PYTHON = 'python3';
    case NODE = 'node';
}
