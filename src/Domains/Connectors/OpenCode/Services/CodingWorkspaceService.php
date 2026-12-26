<?php

declare(strict_types=1);

namespace Kanvas\Connectors\OpenCode\Services;

use Baka\Support\Str;
use Kanvas\Connectors\OpenCode\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Agents\Models\AgentMachine;

/**
 * Where mirrors, worktrees, the opencode store and (on a host) the pinned binaries live on a machine.
 * A machine's own folder wins: kanvas-agent sets one so a Mac needs no root-owned `/srv`.
 */
final class CodingWorkspaceService
{
    public const string DEFAULT_ROOT = '/srv/kanvas';

    public static function rootFor(AgentMachine $machine): string
    {
        $root = Str::trimToNull((string) $machine->workspace_root)
            ?? Str::trimToNull((string) $machine->app->get(ConfigurationEnum::WORKSPACE_ROOT->value))
            ?? self::DEFAULT_ROOT;

        return rtrim($root, '/');
    }
}
