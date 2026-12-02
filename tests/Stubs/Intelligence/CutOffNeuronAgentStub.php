<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use NeuronAI\Providers\AIProviderInterface;
use Override;

class CutOffNeuronAgentStub extends CapturingNeuronAgentStub
{
    public static string $reply = '';

    public static string $stopReason = 'max_tokens';

    #[Override]
    protected function provider(): AIProviderInterface
    {
        return $this->capturedProvider ??= new CutOffNeuronProvider(self::$reply, self::$stopReason);
    }
}
