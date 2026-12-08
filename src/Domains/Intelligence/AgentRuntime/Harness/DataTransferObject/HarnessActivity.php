<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject;

/**
 * One step of a running job as a person watching it reads it: a note the agent wrote, a tool it
 * reached for, or the end of its turn.
 */
final readonly class HarnessActivity
{
    public const string NOTE = 'note';
    public const string TOOL = 'tool';
    public const string DONE = 'done';

    public function __construct(
        public string $kind,
        public string $text,
    ) {
    }
}
