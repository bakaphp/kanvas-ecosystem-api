<?php

declare(strict_types=1);

namespace Kanvas\Connectors\OpenCode\Services;

use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineRuntimeEnum;
use Kanvas\Intelligence\AgentRuntime\Runner\DataTransferObject\RuntimeArtifact;
use Kanvas\Intelligence\Agents\Models\AgentMachine;

/**
 * What kanvas-agent installs on a Mac that runs coding sessions as host processes: a pinned node
 * (opencode's plugins need it, and launchd's PATH sees neither Homebrew's nor nvm's) and the pinned
 * opencode at the same path `prewarm()` installs it to, so the driver cannot tell who installed it.
 */
final class HostRuntimeArtifactsService
{
    public const string NODE_VERSION = '26.15.1';
    public const string NODE_ARCHIVE_SHA256 = '61736b6519adcc3142aba5a7cffe0763cd750f96b58a27ea4c95f109d9fe6515';

    /**
     * @return list<RuntimeArtifact>
     */
    public static function forMachine(AgentMachine $machine): array
    {
        if (! $machine->isRunner() || $machine->runtimeMode() !== MachineRuntimeEnum::HOST) {
            return [];
        }

        $opencode = CodingRuntimeVersionService::upstreamVersion();

        return [
            new RuntimeArtifact(
                name: 'node',
                version: self::NODE_VERSION,
                url: 'https://nodejs.org/dist/v' . self::NODE_VERSION . '/node-v' . self::NODE_VERSION . '-darwin-arm64.tar.gz',
                format: 'tar.gz',
                target: self::nodeDirectory(),
                sha256: self::NODE_ARCHIVE_SHA256,
                stripComponents: 1,
            ),
            new RuntimeArtifact(
                name: 'opencode',
                version: $opencode,
                url: CodingRuntimeVersionService::archiveUrl($opencode),
                format: 'zip',
                target: 'bin/opencode-' . $opencode,
                sha256: CodingRuntimeVersionService::HOST_ARCHIVE_SHA256[$opencode] ?? null,
                checksumsUrl: CodingRuntimeVersionService::checksumsUrl($opencode),
                member: 'opencode',
                mode: '0755',
            ),
        ];
    }

    public static function nodeBin(string $root): string
    {
        return rtrim($root, '/') . '/' . self::nodeDirectory() . '/bin';
    }

    private static function nodeDirectory(): string
    {
        return 'runtime/node-v' . self::NODE_VERSION;
    }
}
