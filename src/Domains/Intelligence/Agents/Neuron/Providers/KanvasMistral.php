<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Providers;

use NeuronAI\Providers\MessageMapperInterface;
use NeuronAI\Providers\Mistral\Mistral;
use Override;

class KanvasMistral extends Mistral
{
    use RecoversUnknownToolCalls;

    #[Override]
    protected function messageMapper(): MessageMapperInterface
    {
        return $this->messageMapper ??= new MistralMessageMapper();
    }
}
