<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Middleware;

use Kanvas\Intelligence\Agents\Services\RunningTurnInboxService;
use Kanvas\Intelligence\Agents\Services\TurnMessageService;
use NeuronAI\Agent\AgentResources;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Events\AIInferenceEvent;
use NeuronAI\Agent\Middleware\AgentMiddleware;
use NeuronAI\Agent\Nodes\AgentNodeInterface;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Workflow\Events\Event;
use Override;

/**
 * Hands the model what the person wrote while its tools ran, so a correction changes the work instead of
 * waiting for its end. RunNeuronChatAction adds it to ChatNode, which puts it after the stop check: a
 * stopped turn takes nothing, and what waits is answered by the next one.
 */
final class ReadsThreadInboxMiddleware extends AgentMiddleware
{
    /** On a message that joined a running turn. Its value is the message's own attachment URLs. */
    public const string JOINED_MEDIA = 'joined_media';

    public function __construct(
        private readonly RunningTurnInboxService $inbox,
        private readonly TurnMessageService $messages,
    ) {
    }

    /** Whatever is counted per turn must not start again at a message that joined it. */
    public static function joinedRunningTurn(Message $message): bool
    {
        return $message->getMetadata(self::JOINED_MEDIA) !== null;
    }

    /**
     * @param Message[] $messages
     * @return list<Message>
     */
    public static function withoutJoined(array $messages): array
    {
        return array_values(array_filter(
            $messages,
            static fn (Message $message): bool => ! self::joinedRunningTurn($message),
        ));
    }

    #[Override]
    protected function beforeAgentNode(
        AgentNodeInterface $node,
        Event $event,
        AgentState $state,
        AgentResources $resources
    ): void {
        // Only the inference after a tool round has no message of its own to send.
        if (! $event instanceof AIInferenceEvent || $state->request->messages !== []) {
            return;
        }

        $prompt = $this->inbox->takeWaiting();

        if ($prompt === null) {
            return;
        }

        $message = $this->messages->build($prompt->text, $prompt->media());
        $message->addMetadata(self::JOINED_MEDIA, $prompt->media());
        $state->request->messages[] = $message;
    }
}
