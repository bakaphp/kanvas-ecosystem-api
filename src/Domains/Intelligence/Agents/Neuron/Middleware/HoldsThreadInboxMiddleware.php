<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Middleware;

use Kanvas\Intelligence\Agents\Services\AgentThreadInboxService;
use NeuronAI\Agent\AgentResources;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Middleware\AgentMiddleware;
use NeuronAI\Agent\Nodes\AgentNodeInterface;
use NeuronAI\Workflow\Events\Event;
use Override;

/**
 * Keeps the thread's hold alive at every step, so a long turn never lets a second one start beside it.
 */
final class HoldsThreadInboxMiddleware extends AgentMiddleware
{
    public function __construct(
        private readonly int $agentId,
    ) {
    }

    #[Override]
    protected function beforeAgentNode(
        AgentNodeInterface $node,
        Event $event,
        AgentState $state,
        AgentResources $resources
    ): void {
        new AgentThreadInboxService($resources->history->getThreadId(), $this->agentId)->extendHold();
    }
}
