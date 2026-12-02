<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use Kanvas\Intelligence\Agents\Neuron\KanvasGenericNeuronAgent;
use NeuronAI\Providers\AIProviderInterface;
use Override;

/**
 * An agent whose answers a test writes turn by turn (ScriptedNeuronProvider::script()).
 */
class ScriptedNeuronAgentStub extends KanvasGenericNeuronAgent
{
    #[Override]
    protected function provider(): AIProviderInterface
    {
        return new ScriptedNeuronProvider();
    }

    #[Override]
    public function instructions(): string
    {
        return implode("\n\n", array_filter([
            $this->agent?->soul,
            $this->agent?->instructions,
            $this->agent?->output_format,
        ]));
    }
}
