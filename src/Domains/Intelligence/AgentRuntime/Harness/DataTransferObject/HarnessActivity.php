<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject;

/**
 * One step of a running job as a person watching it reads it: a note the agent wrote, a tool it
 * reached for, or the end of its turn. ATTENTION is never shown: the job stopped to ask a person
 * something, and the poller is what posts the question.
 */
final readonly class HarnessActivity
{
    public const string NOTE = 'note';
    public const string TOOL = 'tool';
    public const string DONE = 'done';
    public const string ATTENTION = 'attention';

    public function __construct(
        public string $kind,
        public string $text,
    ) {
    }
}
