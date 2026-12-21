<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Chat;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Actions\Chat\RunNeuronChatAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\Stores\ConversationMessageStore;
use Kanvas\Intelligence\Agents\Services\ArtifactBlockService;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Testing\FakeAIProvider;
use Tests\Stubs\Intelligence\FabricatingNeuronAgentStub;
use Tests\Stubs\Intelligence\TranscriptNeuronAgentStub;
use Tests\TestCase;

/**
 * The chat shows the checked reply live and reloads the saved row; when they differ, a card or a draft the
 * checks removed comes back on refresh.
 */
final class CheckedReplyIsWhatIsSavedTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'intelligence'];

    private Agent $agent;

    private const string INVOICE_CARD = '{"version":1,"component":"entity","title":"AR Invoice Created",'
        . '"props":{"id":23026,"type":"deal","title":"Invoice #23026","fields":[{"key":"Status","value":"Draft"}]}}';

    private const string PRODUCT_TABLE = '{"version":1,"component":"table","title":"Productos 4 a 6","props":'
        . '{"columns":[{"key":"name","label":"Producto"}],"rows":[{"name":"Hyundai Tucson 2026 SE"}]}}';

    public function testACardTheChecksRemovedStaysRemovedAfterAReload(): void
    {
        $threadId = (string) Str::uuid();

        $live = $this->runTurn("Here it is.\n\n```kanvas-artifact\n" . self::INVOICE_CARD . "\n```", $threadId);

        $this->assertStringNotContainsString('kanvas-artifact', $live);
        $this->assertStringEndsWith(ArtifactBlockService::UNISSUED_NOTICE, $live);

        $row = $this->savedReply($threadId);
        $this->assertSame($live, $row->content);
        $this->assertSame($live, json_decode($row->steps, true)[0]['content']);
    }

    public function testATableTheModelTypedIsKeptLiveAndAfterAReload(): void
    {
        $threadId = (string) Str::uuid();
        $reply = "Aquí van los siguientes tres:\n\n```kanvas-artifact\n" . self::PRODUCT_TABLE . "\n```";

        $live = $this->runTurn($reply, $threadId);

        $this->assertSame($reply, $live);
        $this->assertSame($reply, $this->savedReply($threadId)->content);
    }

    /** A notice replayed as the agent's own past reply is a shape it would copy into the next one. */
    public function testTheAgentStillReadsBackWhatItWrote(): void
    {
        $threadId = (string) Str::uuid();
        $original = "Here it is.\n\n```kanvas-artifact\n" . self::INVOICE_CARD . "\n```";

        $this->runTurn($original, $threadId);

        $replayed = array_map(
            static fn (Message $message): string => (string) $message->getContent(),
            $this->store()->loadAll($threadId),
        );

        $this->assertSame($original, json_decode($this->savedReply($threadId)->meta, true)['model_content']);
        $this->assertContains("Here it is.\n\n[card shown: AR Invoice Created #23026]", $replayed);
    }

    /** The person was shown only the corrected reply; the rejected draft named an invoice that never existed. */
    public function testADraftTheCorrectionReplacedIsNotShownAfterAReload(): void
    {
        $threadId = (string) Str::uuid();

        $live = $this->runTurn(
            [FabricatingNeuronAgentStub::REPLY, FabricatingNeuronAgentStub::CORRECTED],
            $threadId,
        );

        $this->assertSame(FabricatingNeuronAgentStub::CORRECTED, $live);

        $shown = DB::connection('intelligence')
            ->table('agent_conversation_messages')
            ->where('conversation_id', $this->store()->conversationId($threadId))
            ->where('role', 'assistant')
            ->where('is_public', 1)
            ->pluck('content')
            ->all();

        $this->assertSame([FabricatingNeuronAgentStub::CORRECTED], $shown);
    }

    /**
     * @param string|list<string> $modelReplies
     */
    private function runTurn(string|array $modelReplies, string $threadId): string
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $type = AgentType::factory()->withAppId($app->getId())->create([
            'provider' => 'neuron',
            'handler' => TranscriptNeuronAgentStub::class,
        ]);
        $this->agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($user->getCurrentCompany()->getId())
            ->create([
                'agent_type_id' => $type->getId(),
                'config' => ['provider_fallback_enabled' => false],
            ]);

        $handler = new TranscriptNeuronAgentStub();
        $handler->fakeProvider = new FakeAIProvider(...array_map(
            static fn (string $reply): AssistantMessage => new AssistantMessage($reply),
            (array) $modelReplies,
        ));
        $handler->setConfiguration(agent: $this->agent, user: $user);
        $handler->setThreadId($threadId);

        return new RunNeuronChatAction(
            agent: $this->agent,
            session: null,
            message: 'los siguientes tres',
            app: $app,
            user: $user,
            handler: $handler,
        )->execute();
    }

    private function savedReply(string $threadId): object
    {
        return DB::connection('intelligence')
            ->table('agent_conversation_messages')
            ->where('conversation_id', $this->store()->conversationId($threadId))
            ->where('role', 'assistant')
            ->first();
    }

    private function store(): ConversationMessageStore
    {
        $user = auth()->user();

        return new ConversationMessageStore(
            app: app(Apps::class),
            company: $user->getCurrentCompany(),
            user: $user,
            agentClass: TranscriptNeuronAgentStub::class,
            agent: $this->agent,
            participant: $user,
        );
    }
}
