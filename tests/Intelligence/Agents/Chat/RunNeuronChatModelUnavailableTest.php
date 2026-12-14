<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Chat;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Actions\Chat\RunNeuronChatAction;
use Kanvas\Intelligence\Agents\Exceptions\AgentModelUnavailableException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use NeuronAI\Providers\AIProviderInterface;
use Override;
use Tests\Stubs\Intelligence\CapturingNeuronAgentStub;
use Tests\TestCase;

/**
 * An agent with no model it can use fails every turn the same way. Its caller is often another agent or
 * an app, and a "hiccup" sent it hunting everywhere but the agent's own model setup.
 */
final class RunNeuronChatModelUnavailableTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'intelligence', 'social'];

    public function testTheCallerIsToldWhyTheAgentHasNoModel(): void
    {
        $reply = $this->runTurn();

        $this->assertStringContainsString('setup problem', $reply);
        $this->assertStringContainsString('is set to LLM config #7, which it cannot use', $reply);
        $this->assertStringNotContainsString('hiccup', $reply);
    }

    private function runTurn(): string
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $type = AgentType::factory()->withAppId($app->getId())->create([
            'provider' => 'neuron',
            'handler' => CapturingNeuronAgentStub::class,
        ]);
        $agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($user->getCurrentCompany()->getId())
            ->create(['agent_type_id' => $type->getId()]);

        $handler = new class () extends CapturingNeuronAgentStub {
            #[Override]
            protected function provider(): AIProviderInterface
            {
                throw new AgentModelUnavailableException(
                    'gemini API key is not configured for this agent or app. Agent #1 is set to LLM config #7, '
                    . 'which it cannot use (inactive, deleted or another company\'s).'
                );
            }
        };
        $handler->setConfiguration(agent: $agent, user: $user);

        return new RunNeuronChatAction(
            agent: $agent,
            session: null,
            message: 'read this document',
            app: $app,
            user: $user,
            handler: $handler,
        )->execute();
    }
}
