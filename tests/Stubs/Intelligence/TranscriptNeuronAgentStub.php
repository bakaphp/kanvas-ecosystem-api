<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use Kanvas\Intelligence\Agents\Neuron\KanvasGenericNeuronAgent;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Testing\FakeAIProvider;
use Override;

/**
 * Keeps the real conversation store (agent_conversation_messages), unlike the offline stubs, so a test can
 * compare the reply a turn returned with the row a reload reads.
 */
class TranscriptNeuronAgentStub extends KanvasGenericNeuronAgent
{
    public ?FakeAIProvider $fakeProvider = null;

    #[Override]
    protected function provider(): AIProviderInterface
    {
        return $this->fakeProvider ??= new FakeAIProvider(new AssistantMessage('ok'));
    }

    /**
     * @return list<object>
     */
    #[Override]
    protected function tools(): array
    {
        return [];
    }

    #[Override]
    public function instructions(): string
    {
        return 'Transcript test agent';
    }
}
