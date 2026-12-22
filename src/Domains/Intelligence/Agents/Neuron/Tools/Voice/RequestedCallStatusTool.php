<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Voice;

use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresPersonPresent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\HasConversationHuman;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Voice\Concerns\ActsForPresentRequester;
use Kanvas\Intelligence\Agents\RequestedCalls\RequestedCallsOfRequester;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

/**
 * How the calls the person talking to this agent asked for today went (`request_call`): status,
 * times and the call's summary, from the requests Kanvas keeps on the people called. Only their own
 * requests, and only for an identified person in the conversation, like `request_call`.
 */
#[AgentTool(name: 'Requested Call Status', category: 'voice', readOnly: true)]
class RequestedCallStatusTool extends Tool implements RequiresPersonPresent
{
    use ActsForPresentRequester;
    use HasConversationHuman;
    use HasKanvasContext;

    protected string $name = 'requested_call_status';

    // Names no other tool: the voice spec drops a sentence that names a tool the agent lacks.
    protected ?string $description = 'Tells how the calls the person you are talking to asked you to place '
        . 'today went: who was called, the status (placing, placed, unconfirmed, answered, '
        . 'voicemail, no_answer, busy, failed), when it was asked for and ended, and a summary of the call. '
        . 'Use it when they ask how a call went. Pass people_id to ask about one contact.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'people_id',
                type: PropertyType::INTEGER,
                description: 'Only the calls to this contact, from a contact search or a request_call result. '
                    . 'Leave it out for every call they asked for today.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(?int $people_id = null): array
    {
        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('requested call status');
        }

        $requester = $this->presentRequester();
        if ($requester === null) {
            return $this->noRequester('Nothing was looked up.');
        }

        $people = null;
        if ($people_id !== null) {
            try {
                $people = People::getByIdFromCompanyApp($people_id, $this->company, $this->app);
            } catch (ModelNotFoundException) {
                return [
                    'status' => 'refused',
                    'reason' => 'not_found',
                    'message' => "There is no contact {$people_id} in this company.",
                ];
            }
        }

        $calls = new RequestedCallsOfRequester($requester, $this->app, $this->company)->today($people);

        if ($calls === []) {
            return [
                'status' => 'success',
                'calls' => [],
                'message' => $people !== null
                    ? "{$requester->fullName()} hasn't asked for a call to {$people->getDisplayName()} today."
                    : "{$requester->fullName()} hasn't asked for any calls today.",
            ];
        }

        $underWay = array_filter($calls, fn (array $call): bool => $call['under_way']);

        return [
            'status' => 'success',
            'calls' => $calls,
            'message' => 'Newest first. Tell how each call went in your own words, from its status and summary.'
                . ($underWay !== []
                    ? " A call still under way hasn't ended: {$requester->fullName()} gets a notification "
                        . 'with the outcome when it does.'
                    : ''),
        ];
    }
}
