<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Jobs;

use Illuminate\Http\Request;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Actions\Chat\AgentChatKernel;
use Kanvas\Intelligence\Agents\Exceptions\AgentReplySkippedException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Concerns\AuthenticatesWithSharedSecret;
use Kanvas\Workflow\Jobs\ProcessWebhookJob;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Override;

#[WorkflowAction]
class AgentReceiverJob extends ProcessWebhookJob
{
    use AuthenticatesWithSharedSecret;

    /**
     * Receivers are created with a secret; one without it is matched by its uuid alone, as any receiver.
     */
    #[Override]
    public static function authenticateRequest(Request $request, ReceiverWebhook $receiver): bool
    {
        return blank($receiver->configuration['shared_secret'] ?? null)
            || self::hasValidSharedSecret($request, $receiver);
    }

    /**
     * Whoever posts to an agent receiver talks to the agent.
     */
    #[Override]
    public static function createsWithSharedSecret(): bool
    {
        return true;
    }

    #[Override]
    public function execute(): array
    {
        $configuration = $this->receiver->configuration ?? [];
        $agentId = (int) ($configuration['agent_id'] ?? 0);

        if ($agentId === 0) {
            throw new ValidationException('Receiver configuration is missing required key: agent_id');
        }

        $agent = Agent::getByIdWithGlobalFallback(
            $agentId,
            $this->receiver->app,
            $this->receiver->company,
        );

        $payload = $this->webhookRequest->payload ?? [];
        $messageField = $configuration['message_field'] ?? null;

        $message = $messageField !== null && isset($payload[$messageField])
            ? (string) $payload[$messageField]
            : (string) json_encode($payload);

        try {
            $response = new AgentChatKernel(
                agent: $agent,
                session: null,
                message: $message,
                user: $this->receiver->user,
                // A webhook payload, run as whoever set the receiver up: nobody is asking.
                unattended: true,
                outsideContent: true,
            )->execute();
        } catch (AgentReplySkippedException $e) {
            return [
                'message' => $e->getMessage(),
                'agent_id' => $agent->getId(),
                'response' => null,
            ];
        }

        // LLM agents that complete work entirely via tool calls may return an empty
        // text turn as their closing message. Surface a default so callers can
        // distinguish "ran but silent" from "ran and errored".
        if ($response === '') {
            $response = 'Agent workflow completed. Check CRM for created records.';
        }

        return [
            'message' => 'Agent processed successfully',
            'agent_id' => $agent->getId(),
            'response' => $response,
        ];
    }
}
