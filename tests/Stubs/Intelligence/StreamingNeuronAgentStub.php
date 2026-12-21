<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use Tests\Stubs\Intelligence\Concerns\RunsOffline;

/**
 * Neuron's own fake provider streams its queued replies in chunks, tool calls included, which the
 * Kanvas fakes do not. History stays in memory.
 */
class StreamingNeuronAgentStub extends TranscriptNeuronAgentStub
{
    use RunsOffline;
}
