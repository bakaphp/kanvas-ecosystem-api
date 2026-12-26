<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use Kanvas\Intelligence\Agents\Neuron\SystemUserAgent;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Users\Models\Users;
use NeuronAI\Chat\History\InMemoryMessageStore;
use NeuronAI\Chat\History\MessageStoreInterface;
use NeuronAI\Providers\AIProviderInterface;
use Override;

/**
 * SystemUserAgent (the @mention teammate archetype) wired to a CapturingNeuronProvider + in-memory
 * history so a test can drive a real mention turn with zero network / zero DB conversation writes and
 * read back exactly which content blocks reached the model via CapturingNeuronProvider::$lastMessages.
 * Must extend SystemUserAgent — RespondToMentionJob gates on `instanceof SystemUserAgent`.
 */
class CapturingSystemUserAgentStub extends SystemUserAgent
{
    public static ?Session $lastSession = null;
    public static ?Users $lastConversationHuman = null;
    public static ?bool $lastRendersArtifacts = null;
    public static ?bool $lastUnattended = null;
    public static ?Users $lastRequestingHuman = null;
    public static ?Users $lastPersonAtKeyboard = null;
    public static ?Users $lastPersonInOwnChat = null;

    #[Override]
    protected function provider(): AIProviderInterface
    {
        return new CapturingNeuronProvider('Hola Sistema');
    }

    #[Override]
    protected function messageStore(): MessageStoreInterface
    {
        return new InMemoryMessageStore();
    }

    /**
     * Real tools are replaced with nothing, but the scheduling context the caller wired is recorded —
     * it's what the schedule_* tools would have been built with on this turn.
     *
     * @return list<object>
     */
    #[Override]
    protected function tools(): array
    {
        self::$lastSession = $this->session;
        self::$lastConversationHuman = $this->conversationHuman;
        self::$lastRendersArtifacts = $this->rendersArtifacts;
        self::$lastUnattended = $this->isUnattendedTurn();
        self::$lastRequestingHuman = $this->requestingHuman();
        self::$lastPersonAtKeyboard = $this->personAtKeyboard();
        self::$lastPersonInOwnChat = $this->personInOwnChat();

        return [];
    }

    #[Override]
    public function instructions(): string
    {
        return 'Capturing mention test agent';
    }
}
