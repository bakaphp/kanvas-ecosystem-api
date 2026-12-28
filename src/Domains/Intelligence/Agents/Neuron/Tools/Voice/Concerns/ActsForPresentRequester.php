<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Voice\Concerns;

use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\HasConversationHuman;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Services\KanvasConversationStore;
use Kanvas\Users\Models\Users;

/**
 * The person a requested-call tool acts for: the identified human in the conversation, never the
 * agent's own user. Email, scheduled and @mention turns hand over the agent's user as the "human":
 * nobody asked, so those get null whatever that user's role. Tools using this implement
 * RequiresPersonPresent, so unattended turns get no human at all.
 *
 * @mixin HasConversationHuman
 * @mixin HasKanvasContext
 */
trait ActsForPresentRequester
{
    protected function presentRequester(): ?Users
    {
        $actingAgent = $this->contextAgent();
        $requester = $this->conversationHuman;
        $actedByTheAgent = $requester !== null
            && $actingAgent !== null
            && KanvasConversationStore::actsAsAi($requester, $actingAgent);

        return $actedByTheAgent ? null : $requester;
    }

    /**
     * @return array{status: string, reason: string, message: string}
     */
    protected function noRequester(string $outcome): array
    {
        return [
            'status' => 'refused',
            'reason' => 'no_requester',
            'message' => "{$outcome} I can only do this for a person I can identify; "
                . 'ask them to request it from their own chat or from the phone on their profile.',
        ];
    }
}
