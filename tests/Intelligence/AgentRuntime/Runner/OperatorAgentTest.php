<?php

declare(strict_types=1);

namespace Tests\Intelligence\AgentRuntime\Runner;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Intelligence\Agents\Attributes\AgentTypeDefinition;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\Coding\SelfHostedProgrammingAgent;
use Kanvas\Intelligence\Agents\Neuron\Machines\OperatorAgent;
use Kanvas\Intelligence\Agents\Neuron\SystemUserAgent;
use ReflectionMethod;
use Tests\Intelligence\Integration\Harness\Concerns\CreatesHarnessAgents;
use Tests\TestCase;

/**
 * Operator and Engineer share the computer tools; only Engineer may dispatch code.
 */
class OperatorAgentTest extends TestCase
{
    use CreatesHarnessAgents;
    use DatabaseTransactions;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    private const array COMPUTER_TOOLS = [
        'list_machines',
        'open_on_machine',
        'take_machine_screenshot',
        'computer_screenshot',
        'computer_click',
        'computer_type',
        'computer_keys',
        'computer_scroll',
    ];

    public function testTheOperatorUsesComputersAndCannotCode(): void
    {
        $names = $this->toolNames(new OperatorAgent());

        foreach (self::COMPUTER_TOOLS as $tool) {
            $this->assertContains($tool, $names);
        }

        $this->assertSame([], preg_grep('/coding|pull_request/', $names));
    }

    public function testTheEngineerKeepsBothCodingAndComputers(): void
    {
        $names = $this->toolNames(new SelfHostedProgrammingAgent());

        $this->assertContains('dispatch_self_hosted_coding_task', $names);
        foreach (self::COMPUTER_TOOLS as $tool) {
            $this->assertContains($tool, $names);
        }
    }

    public function testBothCanCloseTheTasksTheyAreGiven(): void
    {
        foreach ([new OperatorAgent(), new SelfHostedProgrammingAgent()] as $handler) {
            $names = $this->toolNames($handler);

            $this->assertContains('get_nervous_system_task', $names);
            $this->assertContains('update_nervous_system_task_status', $names);
            $this->assertSame($names, array_values(array_unique($names)));
        }
    }

    public function testBothPromptsCarryTheComputersSection(): void
    {
        [, , $user] = $this->context();

        foreach ([new OperatorAgent(), new SelfHostedProgrammingAgent()] as $handler) {
            $handler->setConfiguration($this->agentOf($handler), user: $user);
            $instructions = $handler->instructions();

            $this->assertStringContainsString('COMPUTERS:', $instructions);
            $this->assertStringNotContainsString('{COMPUTERS}', $instructions);
        }
    }

    /** An Operator is a system user with a computer: its own role and everything such an agent has. */
    public function testBothFollowTheRoleTheirTeamGaveThem(): void
    {
        [, , $user] = $this->context();

        foreach ([new OperatorAgent(), new SelfHostedProgrammingAgent()] as $handler) {
            $agent = $this->agentOf($handler);
            $agent->update([
                'soul' => 'You are Maya, the marketing lead.',
                'instructions' => 'Review the campaigns every Friday.',
            ]);
            $handler->setConfiguration($agent, user: $user);
            $prompt = $handler->instructions();

            $this->assertSame(1, substr_count($prompt, 'You are Maya, the marketing lead.'), $handler::class);
            $this->assertSame(1, substr_count($prompt, 'Review the campaigns every Friday.'), $handler::class);
            $this->assertSame(1, substr_count($prompt, 'COMPUTERS:'), $handler::class);
        }
    }

    public function testAnAgentCreatedWithACopyOfTheBuiltInPromptDoesNotRepeatIt(): void
    {
        [, , $user] = $this->context();

        foreach ([OperatorAgent::class, SelfHostedProgrammingAgent::class] as $class) {
            $handler = new $class();
            $agent = $this->agentOf($handler);
            $agent->update(['instructions' => new $class()->instructions() . "\nAlways ask Sam before a release."]);
            $handler->setConfiguration($agent, user: $user);
            $prompt = $handler->instructions();

            $this->assertSame(1, substr_count($prompt, 'COMPUTERS:'), $class);
            $this->assertSame(1, substr_count($prompt, 'Always ask Sam before a release.'), $class);
        }

        $this->assertSame(1, substr_count($prompt, 'You do not edit files yourself'));
    }

    public function testTheOperatorHasEveryToolOfASystemUser(): void
    {
        $this->assertSame(
            [],
            array_diff($this->toolNames(new SystemUserAgent()), $this->toolNames(new OperatorAgent()))
        );
    }

    public function testTheOperatorIsAnAgentTypeOfItsOwn(): void
    {
        $this->assertSame('Operator', AgentTypeDefinition::fromClass(OperatorAgent::class)?->name);
        $this->assertSame('Engineer', AgentTypeDefinition::fromClass(SelfHostedProgrammingAgent::class)?->name);
    }

    /**
     * @return list<string>
     */
    private function toolNames(SystemUserAgent $handler): array
    {
        [, , $user] = $this->context();
        $handler->setConfiguration($this->agentOf($handler), user: $user);

        $tools = new ReflectionMethod($handler, 'tools')->invoke($handler);

        return array_values(array_map(fn (object $tool): string => $tool->getName(), $tools));
    }

    private function agentOf(SystemUserAgent $handler): Agent
    {
        [$app, $company, $user] = $this->context();
        $type = AgentType::factory()->withAppId($app->getId())->create([
            'provider' => 'neuron',
            'handler' => $handler::class,
        ]);

        return $this->makeAgent($app, $company, $user, ['agent_type_id' => $type->getId()]);
    }
}
