<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Kanvas\Intelligence\Agents\Jobs\AgentReceiverJob;
use Kanvas\Workflow\Models\ReceiverWebhook;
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
        $receiver = $this->createReceiver();
        $this->assertArrayHasKey('shared_secret', $this->listed($receiver)->json('data.receiverWebhooks.data.0.configuration'));

        $company = auth()->user()->getCurrentCompany();
        $member = $this->createUser();
        $member->roles()->detach();
        $this->actingAs($member, 'api');
        $receiver->companies_id = $member->getCurrentCompany()->getId();
        $receiver->saveOrFail();
        $this->assertNotSame($company->getId(), $receiver->companies_id);

        $this->assertSame(
            ['agent_id' => 1],
            $this->listed($receiver)->json('data.receiverWebhooks.data.0.configuration')
        );
    }

    private function listed(ReceiverWebhook $receiver): TestResponse
    {
        return $this->graphQL(
            'query ($id: Mixed!) {
                receiverWebhooks(where: { column: ID, operator: EQ, value: $id }) { data { configuration } }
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

    private function createReceiver(): ReceiverWebhook
    {
        $action = WorkflowAction::firstOrCreate(['model_name' => AgentReceiverJob::class], ['name' => 'Agent Receiver']);
        $id = $this->graphQL(
            'mutation ($input: ReceiverWebhookInput!) { createReceiverWebhook(input: $input) { id } }',
            ['input' => [
                'action_id' => $action->getId(),
                'name' => 'agent-receiver-' . uniqid(),
                'configuration' => ['agent_id' => 1],
            ]]
        )->assertGraphQLErrorFree()->json('data.createReceiverWebhook.id');

        return ReceiverWebhook::find($id);
    }
}
