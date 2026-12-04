<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Imagick;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Actions\Chat\RunLaravelAgentChatAction;
use Kanvas\Intelligence\Agents\ChatHistory\SentAt;
use Kanvas\Intelligence\Agents\Enums\CaptionTargetEnum;
use Kanvas\Intelligence\Agents\Jobs\DescribeMessageAttachmentsJob;
use Kanvas\Intelligence\Agents\Laravel\Concerns\RemembersConversationsWithinBudget;
use Kanvas\Intelligence\Agents\Laravel\KanvasLaravelAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentHistory;
use Kanvas\Intelligence\Agents\Services\AttachmentBudgetService;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Users\Models\Users;
use Laravel\Ai\Files\Base64Document;
use Laravel\Ai\Files\Base64Image;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Mockery;
use Stringable;
use Tests\TestCase;

class RunLaravelAgentChatActionTest extends TestCase
{
    public function testPersistsToolCallsAndResultsOnTheConversationMessage(): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        // The person chatting is neither the agent's dedicated user nor the company AI agent user (which the
        // authenticated test user is in CI), so the conversation belongs to that person.
        $human = Users::factory()->create();
        $agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create();

        $response = new AgentResponse('inv-1', 'Found 2 products.', new TextUsage(10, 20), new Meta());
        $response->withToolCallsAndResults(
            new Collection([new ToolCall('call-1', 'InventorySearchTool', ['keyword' => 'perfume'])]),
            new Collection([new ToolResult('call-1', 'InventorySearchTool', ['keyword' => 'perfume'], ['hit'])]),
        );

        $handler = Mockery::mock(KanvasLaravelAgent::class);
        $handler->shouldReceive('promptWithConfig')->once()->andReturn($response);

        $result = new RunLaravelAgentChatAction(
            agent: $agent,
            session: null,
            message: 'Recommend a perfume',
            app: $app,
            company: $company,
            user: $human,
            handler: $handler,
        )->execute();

        $this->assertSame('Found 2 products.', $result);

        // Scoped to this handler's class: other tests in the run leave assistant rows for the same user
        // on this connection, and a non-uuid7 id among them sorts above ours.
        $row = DB::connection('intelligence')->table('agent_conversation_messages')
            ->where('user_id', $human->getId())
            ->where('agent', get_class($handler))
            ->where('role', 'assistant')
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($row);

        $usage = json_decode($row->usage, true);

        $steps = json_decode($row->steps, true);
        $this->assertCount(2, $steps, 'a turn that called a tool and answered is two steps');
        $this->assertSame('call-1', $steps[0]['tool_calls'][0]['id']);
        $this->assertSame('InventorySearchTool', $steps[0]['tool_calls'][0]['name']);
        $this->assertSame(['hit'], $steps[0]['tool_calls'][0]['result'], 'the result travels on the call that produced it');
        $this->assertSame('Found 2 products.', $steps[1]['content']);
        $this->assertSame('completed', $row->status);
        $this->assertSame($human->getMorphClass(), $row->participant_type);
        $this->assertSame($human->getId(), (int) $row->participant_id);

        $this->assertSame(10, $usage['input_tokens']);
        $this->assertSame(20, $usage['output_tokens']);
    }

    public function testForwardsImagesToTheModelAsAttachments(): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        $agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create(['user_id' => $user->getId()]);

        $imagePath = $this->writeTempPng();
        $response = new AgentResponse('inv-3', 'I see a 1x1 image.', new TextUsage(1, 1), new Meta());

        $handler = Mockery::mock(KanvasLaravelAgent::class);
        $handler->shouldReceive('promptWithConfig')
            ->once()
            ->with(
                'what is this?',
                Mockery::on(
                    static fn (array $attachments): bool => count($attachments) === 1 && $attachments[0] instanceof Base64Image,
                ),
            )
            ->andReturn($response);

        $result = new RunLaravelAgentChatAction(
            agent: $agent,
            session: null,
            message: 'what is this?',
            app: $app,
            company: $company,
            user: $user,
            handler: $handler,
            media: [$imagePath],
        )->execute();

        unlink($imagePath);

        $this->assertSame('I see a 1x1 image.', $result);
    }

    public function testUnreachableAttachmentIsNotedInThePrompt(): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        $agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create(['user_id' => $user->getId()]);

        $unreachable = 'http://127.0.0.1/pizza.jpg';
        $response = new AgentResponse('inv-4', 'I could not open that image.', new TextUsage(1, 1), new Meta());

        $handler = Mockery::mock(KanvasLaravelAgent::class);
        $handler->shouldReceive('promptWithConfig')
            ->once()
            ->with(
                Mockery::on(
                    static fn (string $prompt): bool => str_starts_with($prompt, 'what pizza is this?')
                        && str_contains($prompt, 'pizza.jpg')
                        && ! str_contains($prompt, $unreachable),
                ),
                [],
            )
            ->andReturn($response);

        $result = new RunLaravelAgentChatAction(
            agent: $agent,
            session: null,
            message: 'what pizza is this?',
            app: $app,
            company: $company,
            user: $user,
            handler: $handler,
            media: [$unreachable],
        )->execute();

        $this->assertSame('I could not open that image.', $result);
    }

    public function testAnImageNoModelCanTakeIsNotedInThePromptInsteadOfFailingTheTurn(): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        $agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create(['user_id' => $user->getId()]);

        $path = tempnam(sys_get_temp_dir(), 'img') . '.heic';
        file_put_contents($path, "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic");
        $response = new AgentResponse('inv-5', 'I could not open that photo.', new TextUsage(1, 1), new Meta());

        $handler = Mockery::mock(KanvasLaravelAgent::class);
        $handler->shouldReceive('promptWithConfig')
            ->once()
            ->with(
                Mockery::on(
                    static fn (string $prompt): bool => str_starts_with($prompt, 'what is this?')
                        && str_contains($prompt, 'Could not load'),
                ),
                [],
            )
            ->andReturn($response);

        $result = new RunLaravelAgentChatAction(
            agent: $agent,
            session: null,
            message: 'what is this?',
            app: $app,
            company: $company,
            user: $user,
            handler: $handler,
            media: [$path],
        )->execute();

        unlink($path);

        $this->assertSame('I could not open that photo.', $result);
    }

    /**
     * A 16 MB screenshot was charged against the turn's 10 MB budget at full size and dropped as too large,
     * when the shrink it would have had brings it under 3.75 MB.
     */
    public function testAnImageOverTheTurnBudgetIsShrunkAndSentInsteadOfDropped(): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        $agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create(['user_id' => $user->getId()]);

        $path = tempnam(sys_get_temp_dir(), 'img') . '.png';
        file_put_contents($path, $this->noisePng(2400, 1600));
        $this->assertGreaterThan(AttachmentBudgetService::MAX_TURN_BYTES, filesize($path));
        $response = new AgentResponse('inv-6', 'A screenshot.', new TextUsage(1, 1), new Meta());

        $handler = Mockery::mock(KanvasLaravelAgent::class);
        $handler->shouldReceive('promptWithConfig')
            ->once()
            ->with(
                'what is this?',
                Mockery::on(
                    static fn (array $attachments): bool => count($attachments) === 1
                        && $attachments[0] instanceof Base64Image
                        && $attachments[0]->mimeType() === 'image/jpeg',
                ),
            )
            ->andReturn($response);

        $result = new RunLaravelAgentChatAction(
            agent: $agent,
            session: null,
            message: 'what is this?',
            app: $app,
            company: $company,
            user: $user,
            handler: $handler,
            media: [$path],
        )->execute();

        unlink($path);

        $this->assertSame('A screenshot.', $result);
    }

    public function testDispatchesCaptionJobToRememberImagesInHistory(): void
    {
        Queue::fake();

        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        $agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create(['user_id' => $user->getId()]);

        $imagePath = $this->writeTempPng();
        $response = new AgentResponse('inv-4', 'noted', new TextUsage(1, 1), new Meta());

        $handler = Mockery::mock(KanvasLaravelAgent::class);
        $handler->shouldReceive('promptWithConfig')->once()->andReturn($response);

        // Session with an entity → the action writes an AgentHistory row and captions its images.
        $session = Mockery::mock(Session::class)->makePartial();
        $session->shouldReceive('entity')->andReturn($agent);
        $session->uuid = 'sess-img-1';

        new RunLaravelAgentChatAction(
            agent: $agent,
            session: $session,
            message: 'check this',
            app: $app,
            company: $company,
            user: $user,
            handler: $handler,
            media: [$imagePath],
        )->execute();

        unlink($imagePath);

        Queue::assertPushed(
            DescribeMessageAttachmentsJob::class,
            static fn (DescribeMessageAttachmentsJob $job): bool => $job->target === CaptionTargetEnum::AGENT_HISTORY
                && $job->attachmentUrls === [$imagePath],
        );
    }

    public function testAQuestionIsSentDatedAndItsRowKeepsTheBareTextAndTheInstant(): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        $agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create(['user_id' => $user->getId()]);

        $sent = null;
        $handler = Mockery::mock(KanvasLaravelAgent::class);
        $handler->shouldReceive('promptWithConfig')
            ->once()
            ->withArgs(function (string $prompt) use (&$sent): bool {
                $sent = $prompt;

                return true;
            })
            ->andReturn(new AgentResponse('inv-9', 'noted', new TextUsage(1, 1), new Meta()));

        $session = Mockery::mock(Session::class)->makePartial();
        $session->shouldReceive('entity')->andReturn($agent);
        $session->uuid = 'sess-dated-' . uniqid();

        new RunLaravelAgentChatAction(
            agent: $agent,
            session: $session,
            message: 'is it still available?',
            app: $app,
            company: $company,
            user: $user,
            handler: $handler,
        )->execute();

        $history = AgentHistory::where('agent_id', $agent->getId())->latest('id')->firstOrFail();

        $this->assertMatchesRegularExpression(
            '/^\[[A-Z][a-z]{2} \d{4}-\d{2}-\d{2} \d{2}:\d{2}\] is it still available\?$/',
            (string) $sent,
        );
        $this->assertSame('is it still available?', $history->input['content']);
        $this->assertSame(
            $sent,
            SentAt::prefix($history->input['content'], SentAt::of($history->created_at, $company->getTimezone())),
            'The replay must rebuild the question exactly as it was sent',
        );
    }

    public function testAnAgentOnThePackageMemoryIsSentItsQuestionUndated(): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        $agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create(['user_id' => $user->getId()]);

        // The package stores the prompt it is given, so a stamp here would be saved and shown in the chat.
        $handler = new class () extends KanvasLaravelAgent {
            use RemembersConversationsWithinBudget;

            public ?string $sent = null;

            public function instructions(): Stringable|string
            {
                return 'test';
            }

            public function agentTools(): iterable
            {
                return [];
            }

            public function promptWithConfig(string $message, array $attachments = []): AgentResponse
            {
                $this->sent = $message;

                return new AgentResponse('inv-10', 'noted', new TextUsage(1, 1), new Meta());
            }
        };
        $handler->setConfiguration($agent);

        $session = Mockery::mock(Session::class)->makePartial();
        $session->shouldReceive('entity')->andReturn($agent);
        $session->uuid = 'sess-memory-' . uniqid();

        new RunLaravelAgentChatAction(
            agent: $agent,
            session: $session,
            message: 'is it still available?',
            app: $app,
            company: $company,
            user: $user,
            handler: $handler,
        )->execute();

        $this->assertSame('is it still available?', $handler->sent);
    }

    public function testForwardsPdfToTheModelAsADocumentAttachment(): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        $agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create(['user_id' => $user->getId()]);

        $pdfPath = $this->writeTempPdf();
        $response = new AgentResponse('inv-5', 'I read the PDF.', new TextUsage(1, 1), new Meta());

        $handler = Mockery::mock(KanvasLaravelAgent::class);
        $handler->shouldReceive('promptWithConfig')
            ->once()
            ->with(
                'summarize this',
                Mockery::on(
                    static fn (array $attachments): bool => count($attachments) === 1 && $attachments[0] instanceof Base64Document,
                ),
            )
            ->andReturn($response);

        new RunLaravelAgentChatAction(
            agent: $agent,
            session: null,
            message: 'summarize this',
            app: $app,
            company: $company,
            user: $user,
            handler: $handler,
            media: [$pdfPath],
        )->execute();

        unlink($pdfPath);

        $this->assertTrue(true);
    }

    private function noisePng(int $width, int $height): string
    {
        $image = new Imagick();
        $image->setSize($width, $height);
        $image->setFormat('rgb');
        $image->setOption('depth', '8');
        $image->readImageBlob(random_bytes($width * $height * 3));
        $image->setFormat('png');
        $image->setImageFormat('png');

        return $image->getImageBlob();
    }

    private function writeTempPng(): string
    {
        // 1x1 transparent PNG — finfo detects image/png, no network needed.
        $bytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
        );
        $path = tempnam(sys_get_temp_dir(), 'img') . '.png';
        file_put_contents($path, $bytes);

        return $path;
    }

    private function writeTempPdf(): string
    {
        // Minimal PDF — the %PDF- header is enough for finfo to report application/pdf.
        $bytes = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";
        $path = tempnam(sys_get_temp_dir(), 'doc') . '.pdf';
        file_put_contents($path, $bytes);

        return $path;
    }

    public function testReturnsStructuredPayloadAsContentForStructuredAgent(): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        $agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create(['user_id' => $user->getId()]);

        // A HasStructuredOutput agent puts its answer in ->structured and leaves
        // ->text empty in JSON mode. The action must surface the JSON, not "".
        $structured = ['recommendations' => [['product' => ['id' => 42]]]];
        $response = new StructuredAgentResponse('inv-2', $structured, '', new TextUsage(1, 2), new Meta());

        $handler = Mockery::mock(KanvasLaravelAgent::class);
        $handler->shouldReceive('promptWithConfig')->once()->andReturn($response);

        $result = new RunLaravelAgentChatAction(
            agent: $agent,
            session: null,
            message: 'un regalo para mi esposo',
            app: $app,
            company: $company,
            user: $user,
            handler: $handler,
        )->execute();

        $this->assertNotSame('', $result, 'Structured agent reply must not be empty.');
        $this->assertJson($result);

        $decoded = json_decode($result, true);
        $this->assertSame(42, $decoded['recommendations'][0]['product']['id']);
    }
}
