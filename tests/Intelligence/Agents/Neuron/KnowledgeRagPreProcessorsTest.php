<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Neuron;

use Kanvas\Intelligence\Agents\Contracts\ConversesWithCustomer;
use Kanvas\Intelligence\Agents\Neuron\BaseRagAgent;
use Kanvas\Intelligence\Agents\Neuron\RAG\PreProcessors\GatedQueryRewrite;
use Kanvas\Intelligence\Agents\Neuron\RAG\PreProcessors\UndatedQuery;
use Kanvas\Intelligence\Agents\Neuron\SystemUserAgent;
use NeuronAI\Providers\AIProviderInterface;
use Override;
use ReflectionMethod;
use Tests\Stubs\Intelligence\FakeNeuronProvider;
use Tests\TestCase;

/**
 * The query rewrite is a full LLM call before retrieval. A teammate's question is explicit and the
 * rewrite cannot see the conversation anyway, so an internal agent skips it; a customer-facing agent
 * keeps it behind GatedQueryRewrite, which only spends it on terse or rambling messages. Every agent
 * searches without the date its question was sent with.
 */
class KnowledgeRagPreProcessorsTest extends TestCase
{
    public function testAnInternalAgentRunsNoQueryRewrite(): void
    {
        $this->assertSame([UndatedQuery::class], $this->preProcessorsOf(new SystemUserAgent()));
    }

    public function testACustomerFacingAgentKeepsTheQueryRewrite(): void
    {
        $agent = new class () extends BaseRagAgent implements ConversesWithCustomer {
            #[Override]
            protected function provider(): AIProviderInterface
            {
                return new FakeNeuronProvider();
            }
        };

        $this->assertSame([UndatedQuery::class, GatedQueryRewrite::class], $this->preProcessorsOf($agent));
    }

    /**
     * @return list<class-string>
     */
    private function preProcessorsOf(BaseRagAgent $agent): array
    {
        return array_map(
            static fn (object $processor): string => $processor::class,
            new ReflectionMethod($agent, 'preProcessors')->invoke($agent),
        );
    }
}
