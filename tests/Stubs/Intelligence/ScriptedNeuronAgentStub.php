<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use NeuronAI\Providers\AIProviderInterface;
use Override;

/**
 * An agent whose answers a test writes turn by turn (ScriptedNeuronProvider::script()).
 */
class ScriptedNeuronAgentStub extends SalesNeuronAgentStub
{
    #[Override]
    protected function provider(): AIProviderInterface
    {
        return new ScriptedNeuronProvider();
    }
}
