<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Providers\ProviderResponse;

/**
 * Answers the way a model does when it runs out of output tokens: whatever text it had written so far,
 * possibly none, and the stop reason that says why it stopped.
 */
class CutOffNeuronProvider extends FakeNeuronProvider
{
    public function __construct(
        string $response,
        private readonly string $stopReason,
    ) {
        parent::__construct($response);
    }

    public function chat(Message ...$messages): ProviderResponse
    {
        self::$lastMessages = $messages;

        return $this->respond(new AssistantMessage($this->response)->setStopReason($this->stopReason));
    }
}
