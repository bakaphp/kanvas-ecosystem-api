<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Voice;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresPersonPresent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\HasConversationHuman;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Voice\Concerns\ActsForPresentRequester;
use Kanvas\Intelligence\Agents\RequestedCalls\Actions\RequestCallAction;
use Kanvas\Intelligence\Agents\RequestedCalls\CallRequest;
use Kanvas\Intelligence\Agents\RequestedCalls\CallSubjects;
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
    use ActsForPresentRequester;
    use HasConversationHuman;
    use HasKanvasContext;

    protected string $name = 'request_call';

    // One sentence per tool named: the voice spec drops a sentence that names a tool the agent lacks.
    protected ?string $description = 'Has a voice agent phone someone for the person you are talking to, '
        . 'for any reason ("call María back about her quote", "call Acme about invoice 1042"). '
        . 'Pass the people_id of a contact from a contact search. '
        . 'For a colleague, pass the user_id from find_team_member instead. '
        . 'Call it right away, without confirmed, and don\'t ask the person before calling it: it dials nothing '
        . 'and returns who would be called, from which number, by which agent, or why not. That preview is the '
        . 'only confirmation question: read it back once, and pass confirmed: true only after they say yes to it.';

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
                    . 'Leave it out when calling a colleague by user_id, or for a call about a record (subject): '
                    . 'then its contacts are offered.',
                required: false,
            ),
            new ToolProperty(
                name: 'user_id',
                type: PropertyType::INTEGER,
                description: 'The colleague to call, from a team member search; never guess one. '
                    . 'Use it instead of people_id: their profile phone is called.',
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
                description: 'Leave it out the first time. true only after the person said yes to the preview. '
                    . 'Without it nothing is dialed.',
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
        ?int $user_id = null,
    ): array {
        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('call request');
        }

        $requester = $this->presentRequester();
        if ($requester === null) {
            return $this->noRequester('Nothing was dialed.');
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
            userId: $user_id,
        ))->execute();
    }
}
