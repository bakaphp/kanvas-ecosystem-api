<?php

declare(strict_types=1);

namespace Tests\Intelligence\Knowledge;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\Neuron\RAG\Retrieval\KnowledgeRetrieval;
use Kanvas\Intelligence\Knowledge\Enums\KnowledgeConfigurationEnum;
use Laravel\Ai\Embeddings;
use NeuronAI\Chat\Messages\UserMessage;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Knowledge switched on for an app with no Typesense key: building the store threw `api_key is not
 * defined` and took the agent's turn with it (KANVAS-ECOSYSTEM-6X2).
 */
// Flips the shared app's knowledge switch: Redis-backed, visible to every paratest process.
#[Group('serial')]
final class KnowledgeRetrievalWithoutTypesenseTest extends TestCase
{
    private Apps $kanvasApp;
    private mixed $typesenseSettings;
    private mixed $knowledgeEnabled;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $this->typesenseSettings = $this->kanvasApp->get('typesense_search_settings');
        $this->knowledgeEnabled = $this->kanvasApp->get(KnowledgeConfigurationEnum::ENABLED->value);
        $this->kanvasApp->set(KnowledgeConfigurationEnum::ENABLED->value, 1);
        $this->kanvasApp->del('typesense_search_settings');
        config(['scout.typesense.api_key' => '']);

        Embeddings::fake(function (): never {
            $this->fail('With no knowledge base there is nothing to embed the question for');
        });
    }

    protected function tearDown(): void
    {
        $this->knowledgeEnabled === null
            ? $this->kanvasApp->del(KnowledgeConfigurationEnum::ENABLED->value)
            : $this->kanvasApp->set(KnowledgeConfigurationEnum::ENABLED->value, $this->knowledgeEnabled);

        if ($this->typesenseSettings !== null) {
            $this->kanvasApp->set('typesense_search_settings', $this->typesenseSettings);
        }

        parent::tearDown();
    }

    public function testRetrievesNothingInsteadOfFailingTheTurn(): void
    {
        $retrieval = new KnowledgeRetrieval($this->kanvasApp, Companies::first());

        $this->assertSame([], $retrieval->retrieve(new UserMessage('Where is the lot?')));
    }
}
