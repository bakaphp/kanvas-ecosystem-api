<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use Kanvas\Intelligence\Agents\Neuron\Orchestrator\ProjectOrchestratorAgent;
use NeuronAI\Chat\History\InMemoryMessageStore;
use NeuronAI\Chat\History\MessageStoreInterface;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Providers\ProviderResponse;
use NeuronAI\Tools\ToolCall;
use Override;

final class SignalReviewAgentStub extends ProjectOrchestratorAgent
{
    #[Override]
    protected function messageStore(): MessageStoreInterface
    {
        return new InMemoryMessageStore();
    }

    #[Override]
    protected function provider(): AIProviderInterface
    {
        return new class () extends FakeNeuronProvider {
            private int $item;

            #[Override]
            public function chat(Message ...$messages): ProviderResponse
            {
                $last = end($messages);
                if (! $last instanceof ToolResultMessage) {
                    $call = ToolCall::make('list_signal_review_items', 'list', []);
                } else {
                    $result = json_decode((string) $last->getToolCalls()[0]->getResult(), true);
                    if (isset($result['items'][0])) {
                        $this->item = $result['items'][0]['item_id'];
                        $call = ToolCall::make('search_signal_destinations', 'search', [
                            'message_id' => $result['items'][0]['message_id'],
                            'target_type' => 'project',
                            'query' => 'Orchard rollout',
                        ]);
                    } elseif (isset($result['matches'][0])) {
                        $call = ToolCall::make('route_signal_review_item', 'route', [
                            'item_id' => $this->item,
                            'target_type' => 'project',
                            'target_id' => $result['matches'][0]['target_id'],
                        ]);
                    } else {
                        return $this->respond(new AssistantMessage('Review complete.'));
                    }
                }

                return $this->respond(new ToolCallMessage(null, [$call]));
            }
        };
    }
}
