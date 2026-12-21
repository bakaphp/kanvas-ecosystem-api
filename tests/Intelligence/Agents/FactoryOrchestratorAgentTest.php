<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\ProjectManagement\FactoryOrchestratorAgent;
use Kanvas\Intelligence\Agents\Neuron\ProjectManagement\ProjectManagerAgent;
use ReflectionMethod;
use Tests\TestCase;
use Tests\Traits\MakesPlans;

/**
 * The factory's orchestrator is a PM that only runs the factory. Offered hiring, tool lookups or
 * automation, a PM sent "code it" looking for a coding tool instead of handing it to the builder.
 */
final class FactoryOrchestratorAgentTest extends TestCase
{
    use DatabaseTransactions;
    use MakesPlans;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    public function testItHoldsTheFactoryToolsAndNoneOfTheStaffingOnes(): void
    {
        $tools = $this->toolNamesOf(new FactoryOrchestratorAgent(), $this->factoryOrchestrator());

        $stages = [
            'start_app_kickoff',
            'start_factory_ticket',
            'start_factory_fix',
            'start_factory_task',
            'start_factory_release',
            'start_factory_upload',
        ];

        foreach ($stages as $tool) {
            $this->assertContains($tool, $tools);
        }

        $this->assertSame([], array_values(array_intersect($tools, FactoryOrchestratorAgent::NOT_FOR_THE_FACTORY)));
    }

    /** A prompt that names a tool the agent does not hold makes the model call it anyway. */
    public function testNothingItReadsNamesAToolItWasNotGiven(): void
    {
        $agent = $this->factoryOrchestrator();
        $handler = new FactoryOrchestratorAgent();
        $tools = $this->toolsOf($handler, $agent);
        $held = array_map(fn (object $tool): string => (string) $tool->getName(), $tools);
        $read = $this->instructionsOf($handler, $agent);

        foreach ($tools as $tool) {
            $read .= ' ' . $tool->getDescription();
        }

        $dangling = array_filter(
            $this->toolNamesOf(new ProjectManagerAgent(), $agent),
            fn (string $name): bool => ! in_array($name, $held, true) && preg_match('/\b' . $name . '\b/', $read) === 1
        );

        $this->assertSame([], array_values($dangling));
    }

    public function testItWorksFromItsOwnManualAndAPlainProjectManagerDoesNot(): void
    {
        $agent = $this->factoryOrchestrator();
        $agent->role = [
            'background' => 'Ship every app through the gates.',
            'steps' => 'Gate 0: the brief scores 70 or more.',
        ];
        $agent->saveOrFail();

        $factory = $this->instructionsOf(new FactoryOrchestratorAgent(), $agent);
        $pm = $this->instructionsOf(new ProjectManagerAgent(), $agent);

        $this->assertStringContainsString('YOUR FACTORY MANUAL', $factory);
        $this->assertStringContainsString('Gate 0: the brief scores 70 or more.', $factory);
        $this->assertStringContainsString('A change to what exists, in that same turn', $factory);
        $this->assertStringContainsString('A NEW FEATURE of an app that exists', $factory);
        $this->assertStringContainsString('never a change and never start_factory_fix', $factory);
        $this->assertStringNotContainsString('STAFF AND AUTOMATE', $factory);
        $this->assertStringNotContainsString('Gate 0: the brief scores 70 or more.', $pm);
        $this->assertStringContainsString('STAFF AND AUTOMATE', $pm, 'every other PM keeps its staffing rules');
    }

    /**
     * A run signs in with the app's Argent secrets, never with a password from the chat: a person gave
     * the production password, the run typed the stale one from the secrets, and nobody had said so.
     */
    public function testItSaysAPasswordGivenInTheChatIsNeverUsed(): void
    {
        $instructions = $this->instructionsOf(new FactoryOrchestratorAgent(), $this->factoryOrchestrator());

        $this->assertStringContainsString('A PASSWORD OR KEY TYPED HERE IS NEVER USED', $instructions);
        $this->assertStringContainsString("app's `.argent/secrets.env`", $instructions);
        $this->assertStringContainsString('KANVAS_PROD_TEST_PASSWORD', $instructions);
    }

    /**
     * "Change the branch to X" was answered "I have no branch tool" while start_factory_task already took a
     * branch: its wording only said "a branch to run".
     */
    public function testChangingTheBranchToTestItIsAFactoryTask(): void
    {
        $agent = $this->factoryOrchestrator();
        $handler = new FactoryOrchestratorAgent();
        $instructions = $this->instructionsOf($handler, $agent);
        $task = array_values(array_filter(
            $this->toolsOf($handler, $agent),
            fn (object $tool): bool => $tool->getName() === 'start_factory_task'
        ))[0];
        $branch = array_values(array_filter(
            $task->getProperties(),
            fn (object $property): bool => $property->getName() === 'branch'
        ))[0];

        $this->assertStringContainsString('"change the branch to X"', $instructions);
        $this->assertStringContainsString('start_factory_task with branch X', $instructions);
        $this->assertStringContainsString('Never answer that you cannot', $instructions);
        $this->assertStringContainsString('switch the checkout to a branch', $task->getDescription());
        $this->assertStringContainsString('change the branch to', $branch->getDescription());
    }

    public function testACommandOnTheMacIsAFactoryTask(): void
    {
        $agent = $this->factoryOrchestrator();
        $handler = new FactoryOrchestratorAgent();
        $instructions = $this->instructionsOf($handler, $agent);
        $task = array_values(array_filter(
            $this->toolsOf($handler, $agent),
            fn (object $tool): bool => $tool->getName() === 'start_factory_task'
        ))[0];

        $this->assertStringContainsString('"reinstall node_modules and pods"', $instructions);
        $this->assertStringContainsString('the person\'s exact words as request, in that same turn', $instructions);
        $this->assertStringContainsString('Never answer that no tool can do it', $instructions);
        $this->assertStringContainsString('run a command they ask for on the checkout', $task->getDescription());
        $this->assertStringContainsString('never answer that no tool can do it', $task->getDescription());
    }

    /** A research question got a branch of its own, and the person could not tell which agent was on it. */
    public function testResearchReadsTheNewestWorkAndSaysWhoIsOnIt(): void
    {
        $instructions = $this->instructionsOf(new FactoryOrchestratorAgent(), $this->factoryOrchestrator());

        $this->assertStringContainsString('RESEARCH AND QUESTIONS ABOUT AN APP never get a branch', $instructions);
        $this->assertStringContainsString('`Read branch: <name>` line, never a `Branch:` line', $instructions);
        $this->assertStringContainsString('what you started and', $instructions);
        $this->assertStringContainsString('which agent works it.', $instructions);
    }

    /** "How can we monetize this?" reached the builder: the research agent is picked by what was asked. */
    public function testTheAgentIsPickedByWhatThePersonAsked(): void
    {
        $instructions = $this->instructionsOf(new FactoryOrchestratorAgent(), $this->factoryOrchestrator());

        $this->assertStringContainsString('WHO WORKS IT is decided by what the person asked', $instructions);
        $this->assertStringContainsString('how the app could make money', $instructions);
        $this->assertStringContainsString('Never start_factory_task for those', $instructions);
        $this->assertStringContainsString('The builder gets only work that runs on the factory Mac', $instructions);
    }

    /** "Make a PR" started the release, which tests the whole app with Argent before opening anything. */
    public function testAPullRequestThePersonAsksForIsOnlyOpened(): void
    {
        $agent = new FactoryOrchestratorAgent();
        $instructions = $this->instructionsOf($agent, $this->factoryOrchestrator());

        $this->assertStringContainsString('"make a PR", "open a pull request"', $instructions);
        $this->assertStringContainsString(
            'never test the app first, and never refuse because of the board',
            $instructions
        );
        $this->assertStringContainsString('start_factory_pull_request', $instructions);
        $this->assertContains('start_factory_pull_request', $this->toolNamesOf($agent, $this->factoryOrchestrator()));
    }

    /** Tools for system agents only are given by the agent's type, so the type names this handler. */
    private function factoryOrchestrator(): Agent
    {
        $agent = $this->makeAgent();
        $agent->type->update(['handler' => FactoryOrchestratorAgent::class]);

        return $agent->refresh();
    }

    /**
     * @return list<object>
     */
    private function toolsOf(ProjectManagerAgent $handler, Agent $agent): array
    {
        $handler->setConfiguration($agent, user: static::$cachedUser);

        return array_values(new ReflectionMethod($handler, 'tools')->invoke($handler));
    }

    /**
     * @return list<string>
     */
    private function toolNamesOf(ProjectManagerAgent $handler, Agent $agent): array
    {
        return array_map(fn (object $tool): string => (string) $tool->getName(), $this->toolsOf($handler, $agent));
    }

    private function instructionsOf(ProjectManagerAgent $handler, Agent $agent): string
    {
        $handler->setConfiguration($agent, user: static::$cachedUser);

        return $handler->instructions();
    }
}
