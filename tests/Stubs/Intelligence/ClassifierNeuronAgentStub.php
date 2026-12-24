<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use Kanvas\Intelligence\Agents\Neuron\Classification\ClassifierAgent;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Testing\FakeAIProvider;
use Override;

/**
 * The real classifier with the model swapped out. The provider is static because the action builds the
 * handler itself, from the class name stored on the agent type.
 */
class ClassifierNeuronAgentStub extends ClassifierAgent
{
    public static ?FakeAIProvider $fakeProvider = null;

    #[Override]
    protected function provider(): AIProviderInterface
    {
        return self::$fakeProvider ??= new FakeAIProvider();
    }
}
