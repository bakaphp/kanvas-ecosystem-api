<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Stores;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Stores\EntityRollupMessageStore;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\UserMessage;
use Tests\TestCase;
use Tests\Traits\MakesLeadConversations;

final class EntityRollupSpeakersTest extends TestCase
{
    use DatabaseTransactions;
    use MakesLeadConversations;

    protected $connectionsToTransact = [null, 'crm', 'social', 'workflow', 'intelligence'];

    private Lead $lead;
    private Agent $reader;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->lead = $this->makeLead();
        $this->reader = $this->agentNamed('Omega');
    }

    public function testAnotherAgentsMessageIsKeptApartAndTheReadersOwnIsBare(): void
    {
        $this->leadMessage(
            $this->lead,
            'Maya called: wants the demo.',
            fromAgent: true,
            verb: 'voice',
            payload: ['agent_id' => $this->agentNamed('Maya')->getId()],
        );
        $this->leadMessage(
            $this->lead,
            'Your files are in.',
            fromAgent: true,
            payload: ['agent_id' => $this->reader->getId()],
        );

        [$other, $own] = $this->load();

        $this->assertInstanceOf(UserMessage::class, $other);
        $this->assertMatchesRegularExpression(
            '/^\[Another agent - Maya · [^\]]+\] Maya called: wants the demo\.$/u',
            (string) $other->getContent()
        );
        $this->assertInstanceOf(AssistantMessage::class, $own);
        $this->assertSame('Your files are in.', $own->getContent());
    }

    public function testAnAgentTheContactKnowsAsTheReaderKeepsReadingAsTheReader(): void
    {
        foreach ([null, 'Omega'] as $publicName) {
            $this->leadMessage(
                $this->lead,
                'Still interested? ' . ($publicName ?? 'follow-up'),
                fromAgent: true,
                payload: ['agent_id' => $this->agentNamed($publicName)->getId()],
            );
        }
        $this->leadMessage($this->lead, 'A message that names no agent.', fromAgent: true);

        $turns = $this->load();

        $this->assertCount(3, $turns);
        $this->assertContainsOnlyInstancesOf(AssistantMessage::class, $turns);
        $this->assertSame('Still interested? follow-up', $turns[0]->getContent());
    }

    private function agentNamed(?string $publicName): Agent
    {
        return Agent::factory()
            ->withAppId($this->lead->apps_id)
            ->withCompanyId($this->lead->companies_id)
            ->create(['public_name' => $publicName]);
    }

    private function load(): array
    {
        return new EntityRollupMessageStore(
            app: $this->lead->app,
            company: $this->lead->company,
            user: auth()->user(),
            entity: $this->lead,
            reader: $this->reader,
        )->loadActive('thread');
    }
}
