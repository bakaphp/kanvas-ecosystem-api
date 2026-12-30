<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject;

use Spatie\LaravelData\Data;

class HarnessPermissionRequest extends Data
{
    /**
     * @param list<string> $resources what the agent wants to act on — the shell command, the path
     */
    public function __construct(
        public readonly string $id,
        public readonly string $action,
        public readonly array $resources = [],
        public readonly ?string $callId = null,
    ) {
    }

    /**
     * One line per command, as a person reads it: a chained shell command arrives as its pieces.
     *
     * @return list<string>
     */
    public function lines(): array
    {
        if (! in_array($this->action, ['shell', 'bash'], true)) {
            return [$this->describe()];
        }

        $commands = array_values(array_filter(
            $this->resources,
            static fn (string $command): bool => ! in_array(trim($command), ['', 'true'], true)
        ));

        return $commands === [] ? [$this->describe()] : $commands;
    }

    public function describe(): string
    {
        return $this->resources === []
            ? $this->action
            : $this->action . ': ' . implode(', ', $this->resources);
    }
}
