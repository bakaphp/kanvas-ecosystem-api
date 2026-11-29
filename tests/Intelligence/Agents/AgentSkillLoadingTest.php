<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Laravel\KanvasLaravelAgent;
use Kanvas\Intelligence\Agents\Laravel\Tools\Capability\LoadSkillTool as LaravelLoadSkillTool;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\Accounting\CFOAgent;
use Kanvas\Intelligence\Agents\Neuron\KanvasGenericNeuronAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Capability\LoadSkillTool as NeuronLoadSkillTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Capability\SkillsToolkit;
use Kanvas\Inventory\Recommendations\Enrichment\Agents\ProductEnrichmentAgent;
use Kanvas\NervousSystem\Capability\Actions\CreateSkillAction;
use Kanvas\NervousSystem\Capability\Actions\GrantSkillToAgentAction;
use Kanvas\NervousSystem\Capability\DataTransferObject\Skill as SkillData;
use Kanvas\NervousSystem\Capability\Models\AgentSkill;
use Kanvas\NervousSystem\Capability\Models\Skill;
use Laravel\Ai\Tools\Request;
use NeuronAI\Tools\ToolInterface;
use ReflectionMethod;
use Stringable;
use Tests\TestCase;

final class AgentSkillLoadingTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'intelligence'];

    public function testANeuronAgentWithoutSkillsHasNoSkillTool(): void
    {
        $handler = $this->neuronAgent($this->createAgent('neuron'));

        $this->assertNotContains('load_skill', $this->neuronToolNames($handler));
        $this->assertSame([], array_filter($handler->getTools(), fn (object $tool): bool => $tool instanceof SkillsToolkit));
    }

    public function testANeuronAgentWithASkillSeesItInItsSystemPrompt(): void
    {
        $agent = $this->createAgent('neuron');
        $skill = $this->grant($agent, description: 'How to answer a quote request.');

        $instructions = $this->resolvedInstructions($this->neuronAgent($agent));

        $this->assertStringContainsString("- {$skill->name}: How to answer a quote request.", $instructions);
        $this->assertContains('load_skill', $this->neuronToolNames($this->neuronAgent($agent)));
    }

    public function testAnAgentThatWritesItsOwnInstructionsStillGetsTheDirectory(): void
    {
        $agent = $this->createAgent('neuron');
        $skill = $this->grant($agent);
        $handler = new CFOAgent();
        $handler->setConfiguration($agent, user: auth()->user());

        $this->assertStringContainsString($skill->name, $this->resolvedInstructions($handler));
    }

    public function testTheNeuronToolReturnsTheSkillTextAndItsFiles(): void
    {
        $agent = $this->createAgent('neuron');
        $skill = $this->grant($agent, instructions: 'Confirm the product, then check stock.', files: ['checklist.md' => 'Never quote out of stock.']);
        $tool = $this->neuronLoadTool($agent);

        $body = $tool($skill->name);
        $file = $tool($skill->name, 'checklist.md');

        $this->assertIsString($body);
        $this->assertStringContainsString("<skill_content name=\"{$skill->name}\">", $body);
        $this->assertStringContainsString('Confirm the product, then check stock.', $body);
        $this->assertStringContainsString('checklist.md', $body);
        $this->assertSame('Never quote out of stock.', $file);
    }

    public function testASecondIdenticalLoadInOneTurnIsAnsweredWithoutRunningAgain(): void
    {
        $agent = $this->createAgent('neuron');
        $skill = $this->grant($agent);
        $tool = $this->neuronLoadTool($agent);

        $tool($skill->name);
        $repeat = (clone $tool)($skill->name);

        $this->assertIsArray($repeat);
        $this->assertSame('noop', $repeat['outcome']);
        $this->assertTrue($repeat['repeat_call']);
        $this->assertStringContainsString('Do the thing.', $repeat['content']);
    }

    public function testANewTurnLoadsTheSkillAgain(): void
    {
        $agent = $this->createAgent('neuron');
        $skill = $this->grant($agent);
        $this->neuronLoadTool($agent)($skill->name);

        $this->assertIsString($this->neuronLoadTool($agent)($skill->name));
    }

    public function testLoadingStampsTheGrant(): void
    {
        $agent = $this->createAgent('neuron');
        $skill = $this->grant($agent);

        $this->neuronLoadTool($agent)($skill->name);

        $lastUsedAt = AgentSkill::query()
            ->where('agent_id', $agent->getId())
            ->where('skill_id', $skill->id)
            ->value('last_used_at');
        $this->assertNotNull($lastUsedAt);
    }

    public function testAskingForAFileTheSkillDoesNotBundleIsNotAUse(): void
    {
        $agent = $this->createAgent('neuron');
        $skill = $this->grant($agent, files: ['checklist.md' => 'Never quote out of stock.']);

        $answer = $this->neuronLoadTool($agent)($skill->name, 'missing.md');

        $this->assertStringContainsString('is not bundled', (string) $answer);
        $lastUsedAt = AgentSkill::query()
            ->where('agent_id', $agent->getId())
            ->where('skill_id', $skill->id)
            ->value('last_used_at');
        $this->assertNull($lastUsedAt);
    }

    public function testAnUnknownSkillIsAnsweredNotThrown(): void
    {
        $agent = $this->createAgent('neuron');
        $this->grant($agent);

        $this->assertStringContainsString('does not exist', (string) $this->neuronLoadTool($agent)('no-such-skill'));
    }

    public function testALaravelAgentWithASkillGetsTheLoader(): void
    {
        $agent = $this->createAgent('laravel');
        $skill = $this->grant($agent, description: 'How to answer a quote request.');

        $loaders = array_values(array_filter(
            $this->laravelAgent($agent)->tools(),
            fn (object $tool): bool => $tool instanceof LaravelLoadSkillTool,
        ));

        $this->assertCount(1, $loaders);
        $this->assertSame('load_skill', $loaders[0]->name());
        $this->assertStringContainsString("- {$skill->name}: How to answer a quote request.", (string) $loaders[0]->description());
        $this->assertStringContainsString('Do the thing.', (string) $loaders[0]->handle(new Request(['name' => $skill->name])));
    }

    public function testALaravelAgentWithoutSkillsHasNoLoader(): void
    {
        $tools = $this->laravelAgent($this->createAgent('laravel'))->tools();

        $this->assertSame([], array_filter($tools, fn (object $tool): bool => $tool instanceof LaravelLoadSkillTool));
    }

    public function testAStructuredOutputAgentHoldingASkillStillSendsNoTools(): void
    {
        $agent = $this->createAgent('laravel');
        $this->grant($agent);
        $enrichment = new ProductEnrichmentAgent();
        $enrichment->setConfiguration($agent);

        $this->assertSame([], iterator_to_array($enrichment->tools(), false));
    }

    public function testBothFrameworksLoadTheSameText(): void
    {
        $neuronAgent = $this->createAgent('neuron');
        $laravelAgent = $this->createAgent('laravel');
        $skill = $this->createSkill();
        new GrantSkillToAgentAction($neuronAgent, $skill)->execute();
        new GrantSkillToAgentAction($laravelAgent, $skill)->execute();

        $laravelLoader = array_values(array_filter(
            $this->laravelAgent($laravelAgent)->tools(),
            fn (object $tool): bool => $tool instanceof LaravelLoadSkillTool,
        ))[0];

        $this->assertSame(
            (string) $laravelLoader->handle(new Request(['name' => $skill->name])),
            $this->neuronLoadTool($neuronAgent)($skill->name),
        );
    }

    private function neuronAgent(Agent $agent): KanvasGenericNeuronAgent
    {
        $handler = new KanvasGenericNeuronAgent();
        $handler->setConfiguration($agent, user: auth()->user());

        return $handler;
    }

    private function neuronLoadTool(Agent $agent): NeuronLoadSkillTool
    {
        foreach ($this->neuronAgent($agent)->getTools() as $tool) {
            if ($tool instanceof SkillsToolkit) {
                return $tool->tools()[0];
            }
        }

        $this->fail('The agent holds a skill but has no skills toolkit.');
    }

    /**
     * @return list<string>
     */
    private function neuronToolNames(KanvasGenericNeuronAgent $handler): array
    {
        $names = [];
        foreach ($handler->getTools() as $tool) {
            foreach ($tool instanceof SkillsToolkit ? $tool->tools() : [$tool] as $inner) {
                if ($inner instanceof ToolInterface) {
                    $names[] = $inner->getName();
                }
            }
        }

        return $names;
    }

    private function resolvedInstructions(object $handler): string
    {
        [$instructions] = new ReflectionMethod($handler, 'resolveTools')->invoke($handler);

        return $instructions->getContent();
    }

    private function laravelAgent(Agent $record): KanvasLaravelAgent
    {
        $agent = new class () extends KanvasLaravelAgent {
            public function instructions(): Stringable|string
            {
                return 'test';
            }

            public function agentTools(): iterable
            {
                return [];
            }
        };
        $agent->setConfiguration($record);

        return $agent;
    }

    /**
     * @param array<string, string> $files
     */
    private function grant(
        Agent $agent,
        string $description = 'A test skill.',
        string $instructions = 'Do the thing.',
        array $files = [],
    ): Skill {
        $skill = $this->createSkill($description, $instructions, $files);
        new GrantSkillToAgentAction($agent, $skill)->execute();

        return $skill;
    }

    /**
     * @param array<string, string> $files
     */
    private function createSkill(
        string $description = 'A test skill.',
        string $instructions = 'Do the thing.',
        array $files = []
    ): Skill {
        return new CreateSkillAction(new SkillData(
            app: app(Apps::class),
            name: 'skill-' . uniqid(),
            frameworks: ['neuron', 'laravel'],
            description: $description,
            definition: ['instructions' => $instructions, 'files' => $files],
        ))->execute();
    }

    private function createAgent(string $provider): Agent
    {
        $app = app(Apps::class);
        $type = AgentType::factory()->withAppId($app->getId())->create(['provider' => $provider]);

        return Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->create(['agent_type_id' => $type->getId()]);
    }
}
