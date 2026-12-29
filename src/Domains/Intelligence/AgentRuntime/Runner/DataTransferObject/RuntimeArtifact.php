<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Runner\DataTransferObject;

/**
 * One pinned download kanvas-agent installs under the machine's workspace root. The agent knows how
 * to fetch, verify and unpack; what to install and which version is decided here, so a new worker or
 * a version bump ships with Kanvas and never needs a new agent.
 */
final readonly class RuntimeArtifact
{
    public function __construct(
        public string $name,
        public string $version,
        public string $url,
        public string $format,
        public string $target,
        public ?string $sha256 = null,
        public ?string $checksumsUrl = null,
        public int $stripComponents = 0,
        public ?string $member = null,
        public ?string $mode = null,
    ) {
    }

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'version' => $this->version,
            'url' => $this->url,
            'sha256' => $this->sha256,
            'checksums_url' => $this->sha256 === null ? $this->checksumsUrl : null,
            'format' => $this->format,
            'strip_components' => $this->stripComponents,
            'member' => $this->member,
            'target' => $this->target,
            'mode' => $this->mode,
        ];
    }
}
