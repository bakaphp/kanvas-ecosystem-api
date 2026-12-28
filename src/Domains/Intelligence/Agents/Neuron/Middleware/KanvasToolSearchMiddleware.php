<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Middleware;

use Kanvas\Intelligence\Agents\Neuron\Tools\System\KanvasToolSearchTool;
use NeuronAI\Agent\AgentResources;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Events\AIInferenceEvent;
use NeuronAI\Agent\Events\ToolCallEvent;
use NeuronAI\Agent\Middleware\ToolSearchMiddleware;
use NeuronAI\Agent\Nodes\AgentNodeInterface;
use NeuronAI\Chat\Messages\ContentBlocks\SystemContent;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Tools\ToolInterface;
use NeuronAI\Workflow\Events\Event;
use Override;

/**
 * Neuron's middleware with the search tool swapped for KanvasToolSearchTool. The tool needs to know
 * how many searches this turn already ran, and the registry keeps the first `tool_search` it was
 * given, so the tool is re-registered on every node with the count read off the turn's messages.
 * Counting from the messages rather than a property keeps it right across a durable-run resume.
 *
 * The prompt replaces Neuron's rather than extending it: the stock "always search before concluding"
 * reads as "search first", and the model searched for tools it already held. The tool also gets the
 * tools the request declares, so a search for one of them answers "you already hold it" rather than
 * a miss list. The prompt also names the pool (toolkits as one line with a count), because the only
 * tools the model can see are the ones a search loaded, and it reported those as all it had.
 */
class KanvasToolSearchMiddleware extends ToolSearchMiddleware
{
    public const string SYSTEM_PROMPT = <<<'PROMPT'
        ---

        ## `tool_search`

        The tools declared in this request are loaded and callable right now; call them directly. `tool_search` only finds tools from a pool that is not declared here, and every search costs a round trip before you can act.

        Search only when no declared tool provides the capability you need. Never search for a tool you can already call, and never search to confirm that a declared tool exists. After a search, the matching tools become callable on the next step.

        Before telling the user a task cannot be done, search once. A search that finds nothing lists every pooled tool you hold; that list is complete, so do not search again for the same need with other words.
        PROMPT;

    /** @var array<string, ToolInterface> */
    private array $poolByName = [];

    /**
     * @param ToolInterface[] $toolPool
     * @param int<1,max> $topN
     */
    public function __construct(array $toolPool, int $topN = 5)
    {
        $topN = max(1, $topN);
        parent::__construct($toolPool, $topN, self::SYSTEM_PROMPT . "\n\n" . self::poolSummary($toolPool, $topN));

        foreach ($toolPool as $tool) {
            $this->poolByName[$tool->getName()] = $tool;
        }
    }

    /**
     * @param ToolInterface[] $toolPool
     */
    private static function poolSummary(array $toolPool, int $topN): string
    {
        $summary = <<<'PROMPT'
            Your searchable pool holds %d tools: %s.

            A search shows at most %d matches and says how many more matched.
            A tool it names but does not load is loaded by searching its exact name.
            Tools a search loaded stay callable until the next user message, so a new turn needs a new search.
            When asked which tools or integrations you have, answer from this pool and the declared tools, never from what one search returned.
            PROMPT;

        return sprintf(
            $summary,
            count($toolPool),
            implode(', ', KanvasToolSearchTool::inventory($toolPool)),
            $topN,
        );
    }

    #[Override]
    protected function beforeAgentNode(
        AgentNodeInterface $node,
        Event $event,
        AgentState $state,
        AgentResources $resources,
    ): void {
        $turn = isset($state->request)
            ? $this->currentTurn([...$resources->history->getMessages(), ...$state->request->messages])
            : [];

        $search = new KanvasToolSearchTool(
            $this->toolPool,
            $this->topN,
            $this->searchesIn($turn),
            $this->declaredTools($resources),
        );
        $resources->tools->remove($search->getName());
        $resources->tools->add($search);

        if ($event instanceof ToolCallEvent) {
            foreach ($this->calledFromPool($event->toolCallMessage) as $tool) {
                $resources->tools->add($tool);
            }
        }

        if (! isset($state->request)) {
            return;
        }

        if ($event instanceof AIInferenceEvent && ! $state->request->instructions->contains($this->systemPrompt)) {
            $state->request->instructions->addContent(new SystemContent($this->systemPrompt));
        }

        foreach ($this->discoverFromMessages($turn) as $tool) {
            $resources->tools->add($tool);
        }
    }

    /**
     * @param Message[] $messages
     * @return Message[]
     */
    #[Override]
    protected function currentTurn(array $messages): array
    {
        return parent::currentTurn(ReadsThreadInboxMiddleware::withoutJoined($messages));
    }

    /**
     * The tools the request carries without a search: everything in the registry that is not the
     * search itself or a pooled tool loaded earlier this turn.
     *
     * @return list<ToolInterface>
     */
    private function declaredTools(AgentResources $resources): array
    {
        return array_values(array_filter(
            $resources->tools->all(),
            fn (mixed $tool): bool => $tool instanceof ToolInterface
                && $tool->getName() !== 'tool_search'
                && ! isset($this->poolByName[$tool->getName()]),
        ));
    }

    /**
     * A miss names every pooled tool, so the model may call one by name without searching. That is a
     * correct call, not a hallucination: load the tool for this node instead of refusing it.
     *
     * @return list<ToolInterface>
     */
    private function calledFromPool(ToolCallMessage $message): array
    {
        $loaded = [];
        foreach ($message->getToolCalls() as $call) {
            if (isset($this->poolByName[$call->getName()])) {
                $loaded[] = $this->poolByName[$call->getName()];
            }
        }

        return $loaded;
    }

    /**
     * Distinct call ids: the turn is the history plus the request, so a call on both counts once.
     *
     * @param Message[] $turn
     */
    private function searchesIn(array $turn): int
    {
        $ids = [];
        foreach ($turn as $message) {
            if (! $message instanceof ToolResultMessage) {
                continue;
            }

            foreach ($message->getToolCalls() as $call) {
                if ($call->getName() === 'tool_search') {
                    $ids[$call->getCallId() ?? spl_object_id($call)] = true;
                }
            }
        }

        return count($ids);
    }
}
