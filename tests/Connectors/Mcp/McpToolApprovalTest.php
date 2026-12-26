<?php

declare(strict_types=1);

namespace Tests\Connectors\Mcp;

use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Approvals\Actions\ApproveAction;
use Kanvas\Approvals\Actions\RejectAction;
use Kanvas\Approvals\Models\ApprovalPolicy;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Connectors\Mcp\Actions\RunApprovedMcpToolAction;
use Kanvas\Connectors\Mcp\Jobs\ResumeAgentFromMcpAsyncJob;
use Kanvas\Connectors\Mcp\Jobs\RunApprovedMcpToolJob;
use Kanvas\Connectors\Mcp\Services\McpConnectionService;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Mcp\CachedMcpConnector;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Capability\Enums\McpAsyncJobStatusEnum;
use Kanvas\NervousSystem\Capability\Models\McpAsyncJob;
use Kanvas\Workflow\Models\Integrations;
use NeuronAI\MCP\McpTransportInterface;
use NeuronAI\Testing\FakeMcpTransport;
use NeuronAI\Tools\ToolOutput;
use Tests\Stubs\Connectors\Mcp\FakeMcpServer;

/** A tool that publishes or spends on ads runs only after a person approves that exact call. */
final class McpToolApprovalTest extends McpTestCase
{
    private const array ARGUMENTS = ['summary' => 'Post the ad'];

    private Agent $agent;

    private Integrations $integration;

    private Session $session;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Notification::fake();

        $this->integration = $this->makeIntegration(['approval_required' => ['createJiraIssue']]);
        $this->agent = $this->makeAgent();
        $this->connectAgent($this->agent, $this->makeMcpTool($this->integration));
        $this->session = Session::firstOrCreateForEntity($this->agent, create: ['agents_id' => $this->agent->getId()]);
    }

    public function testTheCallIsHeldAndThePersonSeesExactlyWhatWouldRun(): void
    {
        $transport = $this->server();

        $answer = $this->ask($transport);

        $this->assertStringContainsString('waiting_for_approval', $answer->getText());
        $this->assertSame([], $this->callsTo($transport), 'Nothing reached the server.');
        $this->assertSame(self::ARGUMENTS, $this->request()->payload['arguments']);
        $this->assertStringContainsString('Create Jira Issue', $this->request()->emailSummary()['name']);
        $this->assertStringContainsString('Post the ad', $this->request()->emailSummary()['details']);
    }

    public function testAskingTwiceOpensOneRequest(): void
    {
        $this->ask();
        $this->ask();

        $this->assertSame(1, McpAsyncJob::query()->where('agents_id', $this->agent->getId())->count());
    }

    public function testApprovedItRunsWithThoseArgumentsAndTheAgentIsResumed(): void
    {
        $this->ask();

        new ApproveAction($this->request(), $this->mcpUser)->execute();

        $run = Queue::pushed(RunApprovedMcpToolJob::class)->sole();
        $transport = $this->server();
        $call = new RunApprovedMcpToolAction($run->call, $run->arguments, $transport)->execute();

        $this->assertSame(self::ARGUMENTS, $this->callsTo($transport)[0]['params']['arguments']);
        $this->assertSame(McpAsyncJobStatusEnum::COMPLETED->value, $call->status);
        $this->assertStringContainsString('Published', $call->resumeInstruction());
        Queue::assertPushedTimes(ResumeAgentFromMcpAsyncJob::class, 1);

        new RunApprovedMcpToolAction($call, $run->arguments, $transport)->execute();
        $this->assertCount(1, $this->callsTo($transport), 'One approval is one call.');
    }

    public function testDeclinedNothingRunsAndTheAgentHearsWhy(): void
    {
        $this->ask();

        new RejectAction($this->request(), $this->mcpUser, 'Wrong logo')->execute();

        $call = $this->heldCall();
        $this->assertSame(McpAsyncJobStatusEnum::DECLINED->value, $call->status);
        $this->assertStringContainsString('Wrong logo', $call->resumeInstruction());
        Queue::assertNotPushed(RunApprovedMcpToolJob::class);
        Queue::assertPushedTimes(ResumeAgentFromMcpAsyncJob::class, 1);

        $this->assertStringContainsString('Wrong logo', $this->ask()->getText(), 'The same call is not asked for again.');
    }

    public function testAToolBlockedAfterItWasAskedForDoesNotRun(): void
    {
        $this->ask();
        $this->integration->metadata = [...$this->integration->metadata, 'exclude' => ['createJiraIssue']];
        $this->integration->saveOrFail();
        $transport = $this->server();

        $call = new RunApprovedMcpToolAction($this->heldCall(), self::ARGUMENTS, $transport)->execute();

        $this->assertSame(McpAsyncJobStatusEnum::FAILED->value, $call->status);
        $this->assertSame([], $this->callsTo($transport));
    }

    public function testTwoWorkersOnOneApprovalMakeOneCall(): void
    {
        $this->ask();
        $transport = $this->server();
        $first = $this->heldCall();
        $second = $this->heldCall();

        new RunApprovedMcpToolAction($first, self::ARGUMENTS, $transport)->execute();
        new RunApprovedMcpToolAction($second, self::ARGUMENTS, $transport)->execute();

        $this->assertCount(1, $this->callsTo($transport));
    }

    public function testAWorkerThatDiesMidCallStillAnswersTheAgent(): void
    {
        $this->ask();
        $call = $this->heldCall();
        $this->assertTrue($call->claimApprovedRun());

        new RunApprovedMcpToolJob($this->mcpApp, $call, self::ARGUMENTS)->failed(null);

        $this->assertSame(McpAsyncJobStatusEnum::FAILED->value, $this->heldCall()->status);
        Queue::assertPushedTimes(ResumeAgentFromMcpAsyncJob::class, 1);
    }

    public function testAnAnswerSavedButNeverDeliveredIsDeliveredNotRunAgain(): void
    {
        $this->ask();
        $call = $this->heldCall();
        $call->finish(McpAsyncJobStatusEnum::COMPLETED, result: 'Published.');

        new RunApprovedMcpToolJob($this->mcpApp, $call, self::ARGUMENTS)->failed(null);

        $this->assertSame(McpAsyncJobStatusEnum::COMPLETED->value, $this->heldCall()->status);
        Queue::assertPushedTimes(ResumeAgentFromMcpAsyncJob::class, 1);
    }

    public function testWithThePolicyOffNothingRunsAndNoTaskIsLeftWaiting(): void
    {
        $this->ask();
        ApprovalPolicy::query()->whereKey($this->request()->approval_policies_id)->update(['is_deleted' => 1]);
        McpAsyncJob::query()->where('agents_id', $this->agent->getId())->delete();
        $transport = $this->server();

        $this->assertTrue($this->ask($transport)->isError());
        $this->assertSame([], $this->callsTo($transport));
        $this->assertSame(0, McpAsyncJob::query()->where('agents_id', $this->agent->getId())->unanswered()->count());
    }

    public function testARunPausedBeforeTheRuleExistedStillAsks(): void
    {
        $transport = $this->server();
        $connector = $this->connector($transport);
        $saved = $connector->__serialize();
        unset($saved['approvalTools']);
        $connector->__unserialize($saved);

        $answer = $connector->invokeTool(['name' => 'fake__createJiraIssue'], self::ARGUMENTS);

        $this->assertStringContainsString('waiting_for_approval', $answer->getText());
    }

    public function testWithNowhereToAnswerItIsRefused(): void
    {
        $transport = $this->server();

        $this->assertTrue($this->ask($transport, conversation: false)->isError());
        $this->assertSame([], $this->callsTo($transport));
    }

    private function ask(?McpTransportInterface $transport = null, bool $conversation = true): ToolOutput
    {
        return $this->connector($transport ?? $this->server(), $conversation)
            ->invokeTool(['name' => 'fake__createJiraIssue'], self::ARGUMENTS);
    }

    private function connector(McpTransportInterface $transport, bool $conversation = true): CachedMcpConnector
    {
        $connector = new McpConnectionService($this->agent, $this->integration, $transport)
            ->connector()
            ->withLedgerContext(1, $this->agent->getId())
            ->withConversation($conversation ? $this->session->uuid : null, $this->mcpUser->getId());
        $connector->toolsFromDescriptors(FakeMcpServer::twoTools(), 'fake');

        return $connector;
    }

    private function server(): FakeMcpTransport
    {
        /** @var FakeMcpTransport $transport */
        $transport = FakeMcpServer::handshakeThenCalls(['content' => [['type' => 'text', 'text' => 'Published.']]]);

        return $transport;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function callsTo(FakeMcpTransport $transport): array
    {
        return array_values(array_filter(
            $transport->getSent(),
            static fn (array $message): bool => ($message['method'] ?? '') === 'tools/call',
        ));
    }

    private function heldCall(): McpAsyncJob
    {
        return McpAsyncJob::query()->where('agents_id', $this->agent->getId())->sole();
    }

    private function request(): ApprovalRequest
    {
        return $this->heldCall()->pendingApproval() ?? $this->fail('No approval was opened.');
    }
}
