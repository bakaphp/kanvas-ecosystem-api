<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Testing\FakeAIProvider;
use Override;

/**
 * Neuron's own fake provider streams its queued replies in chunks, tool calls included, which the
 * Kanvas fakes do not.
 */
class StreamingNeuronAgentStub extends CapturingNeuronAgentStub
{
    public ?FakeAIProvider $streamingProvider = null;

    #[Override]
    protected function provider(): AIProviderInterface
    {
        return $this->streamingProvider ??= new FakeAIProvider(new AssistantMessage('ok'));
    }
}
