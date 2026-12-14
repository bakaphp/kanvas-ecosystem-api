<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Voice;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresPersonPresent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\HasConversationHuman;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\RequestedCalls\Actions\RequestCallAction;
use Kanvas\Intelligence\Agents\RequestedCalls\CallRequest;
use Kanvas\Intelligence\Agents\RequestedCalls\CallSubjects;
use Kanvas\Intelligence\Services\KanvasConversationStore;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

/**
 * Have a voice agent phone a person because the person talking to this agent asked (RequestCallAction).
 * Only for an identified person who is in the conversation: on a call a staff member calling in
 * from the phone on their profile (agents that recognize staff by phone), in chat the signed-in
 * user. Turns nobody is present for (scheduled wakes, plan workers, inbound email) and turns acted
 * by the agent itself place nothing.
 */
#[AgentTool(name: 'Request Call', category: 'voice')]
class RequestCallTool extends Tool implements RequiresPersonPresent
{
    use HasConversationHuman;
    use HasKanvasContext;

    protected string $name = 'request_call';

    protected ?string $description = 'Has a voice agent phone a contact for the person you are talking to, '
        . 'for any reason ("call María back about her quote", "call Acme about invoice 1042"). Find the '
        . 'contact first and pass its people_id. The first call never dials: it returns who would be called, '
        . 'from which number, by which agent, or why not. Read that back, and only after a clear yes call '
        . 'again with confirmed: true.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'reason',
                type: PropertyType::STRING,
                description: 'Why to call, in the words of the person asking. The calling agent is told exactly '
                    . 'this. No phone numbers or emails: who is called comes from people_id, never from this text.',
                required: true,
            ),
            new ToolProperty(
                name: 'people_id',
                type: PropertyType::INTEGER,
                description: 'The contact to call, from a contact search result; never guess or make one up. '
                    . 'Optional only for a call about a record (subject): then its contacts are offered.',
                required: false,
            ),
            new ToolProperty(
                name: 'agent_id',
                type: PropertyType::INTEGER,
                description: 'The voice agent that should call, when the person names one. '
                    . 'Leave it out to use the usual one.',
                required: false,
            ),
            new ToolProperty(
                name: 'subject_type',
                type: PropertyType::STRING,
                description: 'What the call is about, when it is about a record: invoice.',
                required: false,
            ),
            new ToolProperty(
                name: 'subject_id',
                type: PropertyType::INTEGER,
                description: 'The id of that record (the invoice id).',
                required: false,
            ),
            new ToolProperty(
                name: 'confirmed',
                type: PropertyType::BOOLEAN,
                description: 'true only after the person confirmed the preview. Without it nothing is dialed.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        string $reason,
        ?int $people_id = null,
        ?int $agent_id = null,
        ?string $subject_type = null,
        ?int $subject_id = null,
        ?bool $confirmed = null,
    ): array {
        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('call request');
        }

        // Email, scheduled and @mention turns hand over the agent's own user as the "human": nobody
        // asked, so nothing is dialed, whatever that user's role.
        $actingAgent = $this->contextAgent();
        $requester = $this->conversationHuman;
        $actedByTheAgent = $requester !== null
            && $actingAgent !== null
            && KanvasConversationStore::actsAsAi($requester, $actingAgent);
        if ($actedByTheAgent) {
            $requester = null;
        }

        if ($requester === null) {
            return [
                'status' => 'refused',
                'reason' => 'no_requester',
                'message' => 'Nothing was dialed. I can only place a call for a person I can identify; '
                    . 'ask them to request it from their own chat or from the phone on their profile.',
            ];
        }

        try {
            $subject = $subject_type !== null && $subject_id !== null
                ? CallSubjects::find(
                    $subject_type,
                    $subject_id,
                    $this->app,
                    $this->company
                )
                : null;
        } catch (ValidationException $e) {
            return [
                'status' => 'refused',
                'reason' => 'subject',
                'message' => 'Nothing was dialed. ' . $e->getMessage(),
            ];
        }

        return new RequestCallAction(new CallRequest(
            requester: $requester,
            app: $this->app,
            company: $this->company,
            reason: $reason,
            peopleId: $people_id,
            agentId: $agent_id,
            subject: $subject,
            confirmed: $confirmed === true,
        ))->execute();
    }
}
