<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Providers\ProviderResponse;
use Override;

/**
 * Answers a turn that asks for a send decision (a first reach-out, a customer-facing reply) with a
 * decision to send the fixed text, and every other turn with the text itself.
 */
class DecisionAnsweringProvider extends FakeNeuronProvider
{
    #[Override]
    public function chat(Message ...$messages): ProviderResponse
    {
        self::$lastMessages = $messages;

        $asksForDecision = str_contains((string) end($messages)->getContent(), '"send": true');

        return $this->respond(new AssistantMessage(
            $asksForDecision ? json_encode(['send' => true, 'response' => $this->response]) : $this->response
        ));
    }
}
