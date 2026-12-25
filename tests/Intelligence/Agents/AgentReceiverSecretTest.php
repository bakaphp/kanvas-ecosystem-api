<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Kanvas\Intelligence\Agents\Jobs\AgentReceiverJob;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Models\ReceiverWebhookCall;
use Kanvas\Workflow\Models\WorkflowAction;
use Tests\TestCase;

final class AgentReceiverSecretTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'workflow'];

    public function testANewAgentReceiverGetsASecretThatAnEditKeeps(): void
    {
        $receiver = $this->createReceiver();
        $secret = $receiver->configuration['shared_secret'];
        $this->assertSame(40, strlen($secret));

        $this->graphQL(
            'mutation ($id: ID!, $input: UpdateReceiverWebhookInput!) {
                updateReceiverWebhook(id: $id, input: $input) { id }
            }',
            ['id' => $receiver->getId(), 'input' => ['configuration' => ['agent_id' => 2]]]
        )->assertGraphQLErrorFree();

        $this->assertEquals(
            ['agent_id' => 2, 'shared_secret' => $secret],
            ReceiverWebhook::find($receiver->getId())->configuration
        );
    }

    public function testAnEditTurnsAStoredNumberIntoText(): void
    {
        $receiver = $this->createReceiver(['agent_id' => 1, 'shared_secret' => 12345678]);

        $this->graphQL(
            'mutation ($id: ID!, $input: UpdateReceiverWebhookInput!) {
                updateReceiverWebhook(id: $id, input: $input) { id }
            }',
            ['id' => $receiver->getId(), 'input' => ['configuration' => ['agent_id' => 2]]]
        )->assertGraphQLErrorFree();

        $this->assertSame(
            '12345678',
            ReceiverWebhook::find($receiver->getId())->configuration['shared_secret']
        );
    }

    public function testACallNeedsTheSecret(): void
    {
        $receiver = $this->createReceiver();
        $secret = $receiver->configuration['shared_secret'];

        $this->assertFalse(AgentReceiverJob::authenticateRequest($this->requestWith(null), $receiver));
        $this->assertFalse(AgentReceiverJob::authenticateRequest($this->requestWith('wrong'), $receiver));
        $this->assertTrue(AgentReceiverJob::authenticateRequest($this->requestWith($secret), $receiver));
        $this->postJson('/v1/receiver/' . $receiver->uuid, ['comment' => 'hi'])->assertStatus(401);
    }

    public function testAReceiverFromBeforeSecretsKeepsWorking(): void
    {
        $receiver = $this->createReceiver();
        $receiver->configuration = ['agent_id' => 1];

        $this->assertTrue(AgentReceiverJob::authenticateRequest($this->requestWith(null), $receiver));
    }

    public function testOnlyAnAdminReadsTheSecret(): void
    {
        $receiver = $this->createReceiver(['agent_id' => 1, 'mail' => ['host' => 'a', 'api_key' => 'b']]);
        $this->assertArrayHasKey('shared_secret', $this->listed($receiver)->json('data.receiverWebhooks.data.0.configuration'));
        ReceiverWebhookCall::create([
            'receiver_webhooks_id' => $receiver->getId(),
            'url' => 'https://example.com',
            'headers' => ['x-webhook-secret' => ['b'], 'accept' => ['text/html']],
            'payload' => [],
        ]);
        $this->assertArrayHasKey(
            'x-webhook-secret',
            $this->listed($receiver)->json('data.receiverWebhooks.data.0.webhookCalls.0.headers')
        );

        $company = auth()->user()->getCurrentCompany();
        $member = $this->createUser();
        $member->roles()->detach();
        $this->actingAs($member, 'api');
        $receiver->companies_id = $member->getCurrentCompany()->getId();
        $receiver->saveOrFail();
        $this->assertNotSame($company->getId(), $receiver->companies_id);

        $seen = $this->listed($receiver)->json('data.receiverWebhooks.data.0');
        $this->assertEquals(['agent_id' => 1, 'mail' => ['host' => 'a']], $seen['configuration']);
        $this->assertSame(['accept' => ['text/html']], $seen['webhookCalls'][0]['headers']);
    }

    private function listed(ReceiverWebhook $receiver): TestResponse
    {
        return $this->graphQL(
            'query ($id: Mixed!) {
                receiverWebhooks(where: { column: ID, operator: EQ, value: $id }) { data { configuration webhookCalls { headers } } }
            }',
            ['id' => $receiver->getId()]
        )->assertGraphQLErrorFree();
    }

    private function requestWith(?string $secret): Request
    {
        $request = Request::create('/', 'POST');
        $request->headers->set('X-Webhook-Secret', $secret);

        return $request;
    }

    private function createReceiver(array $configuration = ['agent_id' => 1]): ReceiverWebhook
    {
        $action = WorkflowAction::firstOrCreate(['model_name' => AgentReceiverJob::class], ['name' => 'Agent Receiver']);
        $id = $this->graphQL(
            'mutation ($input: ReceiverWebhookInput!) { createReceiverWebhook(input: $input) { id } }',
            ['input' => [
                'action_id' => $action->getId(),
                'name' => 'agent-receiver-' . uniqid(),
                'configuration' => $configuration,
            ]]
        )->assertGraphQLErrorFree()->json('data.createReceiverWebhook.id');

        return ReceiverWebhook::find($id);
    }
}
