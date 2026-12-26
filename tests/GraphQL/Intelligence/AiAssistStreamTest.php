<?php

declare(strict_types=1);

namespace Tests\GraphQL\Intelligence;

use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Enums\AppEnums;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\CreateAIAssistChannelAction;
use Kanvas\Intelligence\Agents\Helpers\AgentChatBroadcastChannel;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Sessions\Models\Session;
use PHPUnit\Framework\Attributes\Group;
use Pusher\Pusher;
use Tests\GraphQL\Intelligence\Concerns\AsksAiAssist;
use Tests\Intelligence\Agents\Concerns\SwitchesBroadcaster;
use Tests\Stubs\Intelligence\FakeAgentHandler;
use Tests\Stubs\Intelligence\StreamingNeuronAgentStub;
use Tests\Stubs\Intelligence\ToolThenAnswerStreamingAgentStub;
use Tests\TestCase;
use Tests\Traits\MakesLeadConversations;

/**
 * The AI Assist answer as it is written, on a channel only the customer's own dealership can open.
 *
 * Serial: it turns AI Assist on for the company, a setting every paratest process shares.
 */
#[Group('serial')]
final class AiAssistStreamTest extends TestCase
{
    use AsksAiAssist;
    use DatabaseTransactions;
    use MakesLeadConversations;
    use SwitchesBroadcaster;

    protected $connectionsToTransact = [null, 'crm', 'social', 'intelligence', 'workflow'];

    private const string SOCKET = '1234.5678';

    protected function setUp(): void
    {
        parent::setUp();

        config(['scout.driver' => 'null', 'queue.default' => 'redis']);
        Queue::fake();
        $this->useBroadcaster('pusher');
        auth()->user()->getCurrentCompany()->set(ConfigurationEnum::AI_ASSIST_ENABLED->value, true);
    }

    protected function tearDown(): void
    {
        // Settings are written to Redis first, which no transaction rolls back.
        $company = Companies::getById((int) self::$cachedUser->currentCompanyId());
        $company->del(ConfigurationEnum::AI_ASSIST_ENABLED->value);
        $company->del(ConfigurationEnum::AI_ASSIST_AGENT_ID->value);

        parent::tearDown();
    }

    public function testAssistNamesItsPrivateChannel(): void
    {
        [$lead, $agent] = $this->openAssist(StreamingNeuronAgentStub::class);
        $session = $this->personSession($lead->people);

        $assist = $this->readAssist($lead->people);

        $this->assertSame('private-' . $assist['broadcast_channel'], $assist['stream_channel']);
        $this->assertSame(AgentChatBroadcastChannel::nameFor($agent, $session->uuid), $assist['broadcast_channel']);
        $this->assertSame($assist, $this->openingAssist($lead->people));
    }

    public function testStreamChannelIsNullWhenTheAgentCannotStream(): void
    {
        [$answersWhole] = $this->openAssist(FakeAgentHandler::class);
        $this->assertNull($this->readAssist($answersWhole->people)['stream_channel']);

        [$lead] = $this->openAssist(StreamingNeuronAgentStub::class);
        $this->assertNotNull($this->readAssist($lead->people)['stream_channel']);

        config(['queue.default' => 'sync']);
        $this->assertNull($this->readAssist($lead->people)['stream_channel'], 'The turn would run in the request');

        config(['queue.default' => 'redis']);
        $this->useBroadcaster('log');
        $this->assertNull($this->readAssist($lead->people)['stream_channel'], 'No Pusher to write on');
    }

    public function testStaffOfTheCompanyMayListen(): void
    {
        [$lead, $agent] = $this->openAssist(StreamingNeuronAgentStub::class);
        $ofTheLead = Session::query()
            ->where('entity_namespace', Lead::class)
            ->where('entity_id', $lead->getId())
            ->sole();

        foreach ([$this->personSession($lead->people), $ofTheLead] as $session) {
            $channel = AgentChatBroadcastChannel::streamNameFor($agent, $session->uuid);

            $this->assertSame(
                ['auth' => 'test-key:' . hash_hmac('sha256', self::SOCKET . ':' . $channel, 'test-secret')],
                json_decode((string) $this->sign($channel)->json('data.authorizeAiAssistStream'), true),
            );
        }
    }

    public function testAnotherCompanyMayNotListen(): void
    {
        [$lead, $agent] = $this->openAssist(StreamingNeuronAgentStub::class);
        $channel = AgentChatBroadcastChannel::streamNameFor($agent, $this->personSession($lead->people)->uuid);
        $companyId = (int) auth()->user()->getCurrentCompany()->getId();

        $outsider = $this->createUser();
        $this->actingAs($outsider, 'api');
        $this->assertNotSame($companyId, (int) $outsider->getCurrentCompany()->getId());
        $this->assertRefused($this->sign($channel));

        // Somebody who left the dealership keeps it as the company they last worked in.
        $outsider->default_company = $companyId;
        $outsider->saveQuietly();
        $outsider->set(Companies::cacheKey(), $companyId);
        $this->assertSame($companyId, (int) $outsider->getCurrentCompany()->getId());
        $this->assertRefused($this->sign($channel));
    }

    /** With an app key on the request, scoping by the company model reads every company. */
    public function testAnAppKeyDoesNotOpenAnotherCompanysChannel(): void
    {
        $company = Companies::factory()->create();
        $people = People::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
        $agent = $this->agent(StreamingNeuronAgentStub::class);
        $agent->update(['companies_id' => $company->getId()]);
        new CreateAIAssistChannelAction($people, app(Apps::class), $agent->getId())->execute();
        $channel = AgentChatBroadcastChannel::streamNameFor($agent, $this->personSession($people)->uuid);

        $this->assertRefused($this->sign($channel));
        $this->assertRefused($this->sign($channel, [
            AppEnums::KANVAS_APP_KEY_HEADER->getValue() => app(Apps::class)->keys()->first()->client_secret_id,
        ]));
    }

    public function testOnlyAnAssistChannelIsSigned(): void
    {
        [$lead, $agent] = $this->openAssist(StreamingNeuronAgentStub::class);
        $assist = $this->personSession($lead->people)->uuid;
        $tenant = $agent->apps_id . '-' . $agent->companies_id;
        $ownChat = (string) $this->ask($lead, $agent, ['session_id' => null, 'async' => true])
            ->json('data.aiAgentUserChat.session_id');
        $this->assertNotSame('', $ownChat);

        $refused = [
            'the public channel' => AgentChatBroadcastChannel::nameFor($agent, $assist),
            'another kind of chat' => 'private-' . AgentChatBroadcastChannel::nameFor($agent, $ownChat),
            'a customer with no session' => "private-agent-chat-{$tenant}-ai-assist-people-999999999-{$tenant}",
            'the wrong tenant in front' => "private-agent-chat-{$agent->apps_id}-999999999-{$assist}",
            'something after the name' => AgentChatBroadcastChannel::streamNameFor($agent, $assist) . '-1',
            'an encrypted channel' => 'private-encrypted-agent-chat-' . $tenant . '-' . $assist,
            'a machine\'s channel' => 'private-runner-machine-1',
        ];

        foreach ($refused as $what => $channel) {
            $this->assertRefused($this->sign($channel), $what);
        }

        $this->assertRefused(
            $this->sign(AgentChatBroadcastChannel::streamNameFor($agent, $assist), socket: '1.2:presence-x'),
            'a socket that is not one',
        );

        // An empty name becomes null on the way in, so GraphQL refuses it before the resolver does.
        $nothing = $this->sign('');
        $this->assertNotEmpty($nothing->json('errors'));
        $this->assertNull($nothing->json('data.authorizeAiAssistStream'));
    }

    public function testPiecesGoOnlyToThePrivateChannel(): void
    {
        [$lead, $agent] = $this->openAssist(ToolThenAnswerStreamingAgentStub::class);
        $agent->update(['config' => ['provider_fallback_enabled' => false]]);
        $assist = $this->readAssist($lead->people);
        $sent = $this->recordPusher();

        $response = $this->ask($lead, $agent, ['stream' => true]);

        $this->assertAsked($response);
        $this->assertTrue($response->json('data.aiAgentUserChat.streaming'));
        $this->assertSame('pending', $response->json('data.aiAgentUserChat.status'));
        $this->assertNotNull($response->json('data.aiAgentUserChat.question_id'));

        $this->runQueuedTurn();

        $pieces = array_filter($sent->events, fn (array $event): bool => $event['channel'] === $assist['stream_channel']);
        $elsewhere = array_filter($sent->events, fn (array $event): bool => $event['channel'] !== $assist['stream_channel']);

        $names = array_column($pieces, 'name');
        $this->assertContains('tool-call', $names);
        $this->assertContains('tool-result', $names);
        $this->assertSame(
            ToolThenAnswerStreamingAgentStub::ANSWER,
            implode('', array_map(
                fn (array $event): string => $event['name'] === 'text'
                    ? (string) json_decode($event['data'], true)['data']['content']
                    : '',
                $pieces,
            )),
        );

        // The end of the turn is still told on the public channel, with ids only.
        $this->assertContains(AgentChatBroadcastChannel::RESPONSE_EVENT, array_column($elsewhere, 'name'));
        $this->assertSame([], array_intersect(['text', 'reasoning', 'tool-call', 'tool-result'], array_column($elsewhere, 'name')));
        $public = (string) json_encode(array_values($elsewhere));
        foreach ([self::QUESTION, ToolThenAnswerStreamingAgentStub::ANSWER, 'search_leads'] as $secret) {
            $this->assertStringNotContainsString($secret, $public);
        }

        $everything = (string) json_encode($sent->events);
        $this->assertStringNotContainsString(ToolThenAnswerStreamingAgentStub::TOOL_INPUT, $everything);
        $this->assertStringNotContainsString(ToolThenAnswerStreamingAgentStub::TOOL_OUTPUT, $everything);
    }

    /**
     * Everything this server hands to Pusher from now on, the live pieces and the broadcast events
     * alike, in `events`.
     */
    private function recordPusher(): Pusher
    {
        $pusher = new class ('test-key', 'test-secret', '1') extends Pusher {
            /** @var list<array{channel: string, name: string, data: string}> */
            public array $events = [];

            public function trigger(
                $channels,
                string $event,
                $data,
                array $params = [],
                bool $already_encoded = false
            ): object {
                foreach ((array) $channels as $channel) {
                    $this->events[] = ['channel' => (string) $channel, 'name' => $event, 'data' => (string) json_encode($data)];
                }

                return (object) [];
            }

            public function triggerBatch(array $batch = [], bool $already_encoded = false): object
            {
                array_push($this->events, ...$batch);

                return (object) [];
            }
        };

        Broadcast::extend('recording', fn (): PusherBroadcaster => new PusherBroadcaster($pusher));
        config([
            'broadcasting.default' => 'recording',
            'broadcasting.connections.recording' => ['driver' => 'recording'],
        ]);

        return $pusher;
    }

    /**
     * @param array<string, string> $headers
     */
    private function sign(string $channel, array $headers = [], string $socket = self::SOCKET): TestResponse
    {
        return $this->graphQL('
            mutation($channel: String!, $socket: String!) {
                authorizeAiAssistStream(channel_name: $channel, socket_id: $socket)
            }
        ', ['channel' => $channel, 'socket' => $socket], [], $headers);
    }

    private function assertRefused(TestResponse $response, string $what = ''): void
    {
        $this->assertNull($response->json('data.authorizeAiAssistStream'), $what);
        $this->assertSame('You cannot listen to this channel.', $response->json('errors.0.message'), $what);
    }

    /**
     * @return array<string, mixed>
     */
    private function readAssist(People $people): array
    {
        return $this->graphQL('
            query($id: Mixed!) {
                peoples(where: { column: ID, operator: EQ, value: $id }) {
                    data { aiAssist { session_id broadcast_channel stream_channel } }
                }
            }
        ', ['id' => $people->getId()])->json('data.peoples.data.0.aiAssist');
    }

    /**
     * @return array<string, mixed>
     */
    private function openingAssist(People $people): array
    {
        return $this->graphQL('
            mutation($id: ID!) {
                openPeopleAiAssist(people_id: $id) { session_id broadcast_channel stream_channel }
            }
        ', ['id' => $people->getId()])->json('data.openPeopleAiAssist');
    }
}
