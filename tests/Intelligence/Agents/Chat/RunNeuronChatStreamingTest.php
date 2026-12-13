<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Chat;

use Closure;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Actions\Chat\RunNeuronChatAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\Tools\Common\RenderArtifactTool;
use Kanvas\Intelligence\Agents\Services\ArtifactBlockService;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Testing\FakeChannel;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Workflow\Streaming\ProtocolEvent;
use Tests\Stubs\Intelligence\FakeAgentHandler;
use Tests\Stubs\Intelligence\StreamingNeuronAgentStub;
use Tests\Stubs\Intelligence\Tools\CallbackTool;
use Tests\TestCase;

final class RunNeuronChatStreamingTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'intelligence', 'ecosystem'];

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $app = app(Apps::class);
        $type = AgentType::factory()->withAppId($app->getId())->create([
            'provider' => 'neuron',
            'handler' => StreamingNeuronAgentStub::class,
        ]);

        $this->agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->create([
                'agent_type_id' => $type->getId(),
                'config' => ['provider_fallback_enabled' => false],
            ]);
    }

    public function testTheReplyIsStreamedInPiecesAndStillReturnedWhole(): void
    {
        $channel = new FakeChannel();
        $provider = new FakeAIProvider(new AssistantMessage('Hola, aquí estoy.'))->setStreamChunkSize(4);

        $reply = $this->runTurn($this->handler($provider), static fn (): FakeChannel => $channel);

        $this->assertSame('Hola, aquí estoy.', $reply);

        $pieces = [];
        foreach ($channel->getSent() as $event) {
            if ($event->type === 'text') {
                $pieces[] = $event->data['content'];
            }
        }

        $this->assertGreaterThan(1, count($pieces), 'The reply arrives in pieces, not as one event');
        $this->assertSame('Hola, aquí estoy.', implode('', $pieces));
        $channel->assertCompleted();
    }

    public function testAToolCallShowsItsNameButNeverItsInputsOrOutput(): void
    {
        $tool = new CallbackTool(
            'search_leads',
            'Find leads.',
            static fn (?string $query): string => 'Ana Pérez, ana@example.com',
            [new ToolProperty(name: 'query', type: PropertyType::STRING, description: 'Search text.', required: true)],
        );
        $call = new ToolCall(name: 'search_leads', callId: 'call_1', inputs: ['query' => 'secret-name']);
        $handler = $this->handler(new FakeAIProvider(
            new ToolCallMessage(tools: [$call]),
            new AssistantMessage('Found one lead.'),
        ));
        $handler->addTool($tool);
        $channel = new FakeChannel();

        $reply = $this->runTurn($handler, static fn (): FakeChannel => $channel);

        $this->assertSame('Found one lead.', $reply);

        $types = array_map(static fn (ProtocolEvent $event): string => $event->type, $channel->getSent());
        $this->assertContains('tool-call', $types);
        $this->assertContains('tool-result', $types);
        $this->assertNotContains('tool-argument', $types, 'Argument pieces spell out the inputs');

        foreach ($channel->getSent() as $event) {
            if (in_array($event->type, ['tool-call', 'tool-result'], true)) {
                $this->assertSame('search_leads', $event->data['name']);
                $this->assertSame('call_1', $event->data['callId']);
            }
        }

        $wire = (string) json_encode(array_column($channel->getSent(), 'data'));
        $this->assertStringNotContainsString('secret-name', $wire);
        $this->assertStringNotContainsString('ana@example.com', $wire);
    }

    /**
     * The fallback reply follows on `agent.chat.response`; an `error` frame ahead of it would call an
     * answered turn failed.
     */
    public function testAFailedTurnEndsTheStreamWithoutAnErrorFrame(): void
    {
        $channel = new FakeChannel();

        $reply = $this->runTurn($this->handler(new FakeAIProvider()), static fn (): FakeChannel => $channel);

        $this->assertNotSame('', $reply, 'The person still gets the fallback reply');
        $channel->assertNothingSent();
        $channel->assertFailed();
    }

    /** The check that removes hand-written cards reads the turn's tool results; a streamed turn must carry them. */
    public function testACardRenderArtifactReturnedSurvivesAStreamedTurn(): void
    {
        $props = json_encode(['items' => [['label' => 'Published', 'value' => 17]]]);
        $block = new RenderArtifactTool()(component: 'stats', props: $props)['block'];
        $call = new ToolCall(
            name: 'render_artifact',
            callId: 'call_1',
            inputs: ['component' => 'stats', 'props' => $props],
        );
        $handler = $this->handler(new FakeAIProvider(
            new ToolCallMessage(tools: [$call]),
            new AssistantMessage("Inventory:\n\n" . $block),
        ));
        $handler->addTool(new RenderArtifactTool());
        $handler->setRendersArtifacts(true);

        $reply = $this->runTurn($handler, static fn (): FakeChannel => new FakeChannel());

        $this->assertStringContainsString($block, $reply);
        $this->assertStringNotContainsString(ArtifactBlockService::UNISSUED_NOTICE, $reply);
    }

    public function testWithoutAChannelTheTurnIsNotStreamed(): void
    {
        $provider = new FakeAIProvider(new AssistantMessage('Buffered.'));

        $this->assertSame('Buffered.', $this->runTurn($this->handler($provider), null));
        $provider->assertMethodCallCount('chat', 1);
        $provider->assertMethodCallCount('stream', 0);
    }

    public function testAHandlerThatIsNotANeuronAgentIgnoresTheChannel(): void
    {
        $channel = new FakeChannel();

        $reply = $this->runTurn(new FakeAgentHandler(), static fn (): FakeChannel => $channel);

        $this->assertSame('This is a fake agent response.', $reply);
        $channel->assertNothingSent();
    }

    private function handler(FakeAIProvider $provider): StreamingNeuronAgentStub
    {
        $handler = new StreamingNeuronAgentStub();
        $handler->fakeProvider = $provider;
        $handler->setConfiguration(agent: $this->agent, user: auth()->user());

        return $handler;
    }

    private function runTurn(mixed $handler, ?Closure $streamTo): string
    {
        return new RunNeuronChatAction(
            agent: $this->agent,
            session: null,
            message: 'busca a Ana',
            app: app(Apps::class),
            user: auth()->user(),
            handler: $handler,
            streamTo: $streamTo,
        )->execute();
    }
}
