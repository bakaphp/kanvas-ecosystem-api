<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Contracts;

use Illuminate\Database\Eloquent\Model;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Contracts\AgentTypeHandler;
use Kanvas\Intelligence\Agents\Contracts\ProvidesToolDependencies;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Users\Models\Users;
use NeuronAI\Agent\AgentInterface;
use NeuronAI\Agent\AgentState;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\UserMessage;

/**
 * Every entry point binds a thread (AgentInterface::setThreadId) before running: the session uuid in
 * userChat, the entity uuid on a channel, a suffixed parent thread for a sub-agent.
 */
interface BehavesAsKanvasAgent extends AgentInterface, ProvidesToolDependencies, AgentTypeHandler
{
    /** Opens the block of a turn's own context (the time) that travels with the question, not the instructions. */
    public const string TURN_CONTEXT_OPENING = '<turn-context>';

    public function setConfiguration(Agent $agent, ?Model $entity = null, ?Users $user = null): void;

    public function setSession(?Session $session): void;

    public function setCurrentLead(?Lead $lead): void;

    /** @param list<string> $media */
    public function setTurnMedia(array $media): void;

    /**
     * The Social message this turn answers: what its memory entry is matched by.
     *
     * @param list<int> $burstMessageIds Every Social message represented in a combined prompt
     */
    public function setInboundMessageId(?int $messageId, array $burstMessageIds = []): void;

    /** Flag the current turn's user message private (persisted is_public=0) so the UI hides it. */
    public function setTurnId(?string $turnId, ?string $said = null): void;

    public function currentTurnId(): ?string;

    public function setPrivateUserTurn(bool $private): void;

    public function setUnattendedTurn(bool $unattended): void;

    /** For a sub-agent: its parent found no person asking, and the parent's own user looks like one to it. */
    public function setNobodyAsking(bool $nobodyAsking): void;

    /** The message was written outside Kanvas, so the turn carries nobody's admin rights. */
    public function setOutsideContentTurn(bool $outsideContent): void;

    public function setConversationHuman(?Users $user): void;

    /** Whether the reply lands on a surface that renders `kanvas-artifact` blocks (the admin userChat). */
    public function setRendersArtifacts(bool $renders): void;

    public function persistsTurnsToConversationStore(): bool;

    /** The live question, in the form this agent's store will replay it on the next turn. */
    public function openTurn(string $text): UserMessage;

    public function resolvedModelName(): string;

    /**
     * The turn a dead worker left behind for this thread and this message, continued from its last
     * committed step: tools that already ran are not run again. Null when there is nothing to recover.
     */
    public function recoverInterruptedRun(Message $inbound): ?AgentState;

    /** Drop what the person wrote in a cancelled turn from the model's window and release the thread. */
    public function discardTurn(Message ...$messages): void;
}
