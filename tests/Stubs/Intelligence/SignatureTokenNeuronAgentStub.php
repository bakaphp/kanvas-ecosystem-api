<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use NeuronAI\Providers\AIProviderInterface;
use Override;

/**
 * An agent that signs its reply with the `[SIGNATURE]` token, the way a writer does in an email.
 */
class SignatureTokenNeuronAgentStub extends SalesNeuronAgentStub
{
    #[Override]
    protected function provider(): AIProviderInterface
    {
        return new FakeNeuronProvider("Thanks for writing.\n\n[SIGNATURE]\n\nSee you soon.");
    }
}
