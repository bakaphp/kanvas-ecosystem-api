<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Providers\ProviderResponse;
use Override;

/**
 * Answers a first reach-out the way its trigger asks, with a decision to send the fixed text, and
 * every other turn with the text itself.
 */
class ReachOutAnsweringProvider extends FakeNeuronProvider
{
    #[Override]
    public function chat(Message ...$messages): ProviderResponse
    {
        self::$lastMessages = $messages;

        $isReachOut = str_contains((string) end($messages)->getContent(), '"send": false');

        return $this->respond(new AssistantMessage(
            $isReachOut ? json_encode(['send' => true, 'response' => $this->response]) : $this->response
        ));
    }
}
