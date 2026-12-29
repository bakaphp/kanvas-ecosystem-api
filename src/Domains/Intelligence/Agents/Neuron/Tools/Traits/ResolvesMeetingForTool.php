<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Traits;

use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Search\MeetingSearchService;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\HasConversationHuman;
use Kanvas\Intelligence\Services\KanvasConversationStore;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;

/**
 * A meeting is read by the person who recorded it and by the people it was shared with, so a meeting
 * tool reads as the person asking and as nobody else:
 *
 *   $meetings = $this->meetingsOfPersonAskingOrDenial();
 *   if (is_array($meetings)) { return $meetings; }
 *
 *   $meeting = $this->resolveMeetingOrError($meetings, $meeting_id);
 *   if (is_array($meeting)) { return $meeting; }
 *
 * The reader is only ever the human the host handed over through `forConversationHuman()`. The
 * context user is never a stand-in: it is the agent's own user on a mention, and whoever set a
 * receiver up on a webhook turn, and either would read that person's meetings out to a stranger.
 *
 * Requires HasKanvasContext on the host.
 */
trait ResolvesMeetingForTool
{
    use HasConversationHuman;
    use ReportsToolOutcome;

    /**
     * @return MeetingSearchService|array<string, mixed>
     */
    protected function meetingsOfPersonAskingOrDenial(): MeetingSearchService|array
    {
        $say = 'Say plainly that you cannot read meetings here. Do not answer from memory and do not retry.';

        if (! $this->hasTenantContext()) {
            return $this->denied(
                $this->tenantContextMissingError('meetings')['message'],
                ['status' => 'no_tenant_context'],
                guidance: $say,
            );
        }

        if ($this->isCustomerSurface()) {
            return $this->denied(
                'Meetings are internal and cannot be read in a conversation with a customer.',
                ['status' => 'customer_surface'],
                guidance: $say,
            );
        }

        $person = $this->conversationHuman;
        $agent = $this->contextAgent();

        if ($person === null || ($agent !== null && KanvasConversationStore::actsAsAi($person, $agent))) {
            return $this->denied(
                'Meetings are read only by the person who recorded them and the people they were shared with, '
                . 'and nobody is identified as asking right now, so no meeting can be read.',
                ['status' => 'no_person_asking'],
                guidance: 'Say plainly that meetings can only be read when a person who can see them asks in '
                    . 'their own chat. '
                    . 'Do not answer from memory and do not retry.',
            );
        }

        return new MeetingSearchService($person, $this->company, $this->app);
    }

    /**
     * A meeting the person cannot see answers exactly like one that does not exist.
     *
     * @return Meeting|array<string, mixed>
     */
    protected function resolveMeetingOrError(MeetingSearchService $meetings, int $meetingId): Meeting|array
    {
        return $meetings->find($meetingId) ?? $this->notFound(
            [
                'success' => false,
                'error' => sprintf('No meeting %d among the meetings the person asking can read.', $meetingId),
            ],
            guidance: 'Do not guess another id: search the meetings first and use a meeting_id from the result.',
        );
    }
}
