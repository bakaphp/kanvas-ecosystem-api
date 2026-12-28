<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Services;

use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Intelligence\Agents\Contracts\ConversesWithCustomer;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Contracts\BehavesAsKanvasAgent;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\Chat\Messages\UserMessage;

/**
 * Builds the user messages of one turn. One instance per turn: its attachments share one byte budget,
 * whichever message brought them.
 */
final class TurnMessageService
{
    private readonly AttachmentBudgetService $budget;

    /** @var list<UserMessage> */
    private array $built = [];

    public function __construct(
        private readonly Agent $agent,
        private readonly mixed $handler,
    ) {
        $this->budget = new AttachmentBudgetService();
    }

    /**
     * Every user message a turn sends is opened here, so each goes out the way its store replays it.
     */
    public function open(string $text): UserMessage
    {
        return $this->handler instanceof BehavesAsKanvasAgent
            ? $this->handler->openTurn($text)
            : new UserMessage($text);
    }

    /**
     * @param list<string> $media
     */
    public function build(string $text, array $media): UserMessage
    {
        $message = $this->open($text);
        $this->built[] = $message;

        foreach ($media as $attachment) {
            $this->attach($message, $attachment);
        }

        $overBudget = $this->budget->takeSkippedNote();

        if ($overBudget !== null) {
            $message->addContent(new TextContent($overBudget));
        }

        return $message;
    }

    /**
     * @return list<UserMessage> what the person wrote this turn, oldest first
     */
    public function built(): array
    {
        return $this->built;
    }

    private function attach(UserMessage $message, string $attachment): void
    {
        $binary = AttachmentFetchService::fetch($attachment);

        if ($binary === null) {
            $message->addContent(new TextContent(AttachmentFetchService::unavailableNote($attachment)));

            return;
        }

        $mimeType = FilesystemServices::detectMimeTypeFromBytes($binary);

        if ($this->handler instanceof BehavesAsKanvasAgent && $this->needsTranscript($this->handler, $mimeType)) {
            if ($this->budget->admits($attachment, strlen($binary))) {
                $message->addContent(new TextContent($this->voiceNoteText($this->handler, $binary, $mimeType)));
            }

            return;
        }

        $block = AttachmentDescriptionService::contentBlockFor(
            $binary,
            $mimeType,
            allowStructuredText: ! $this->handler instanceof ConversesWithCustomer
        );

        if ($block !== null && $this->budget->admitsBlock($attachment, $block)) {
            $message->addContent($block);
        }
    }

    /**
     * A voice note on a model that cannot listen is sent as words instead of bytes: the block would
     * be dropped on the floor and the agent would answer a customer it never heard.
     */
    private function needsTranscript(BehavesAsKanvasAgent $handler, string $mimeType): bool
    {
        return AttachmentDescriptionService::nativeKind($mimeType) === 'audio'
            && ! AttachmentDescriptionService::providerHearsAudio($handler->getProvider());
    }

    private function voiceNoteText(BehavesAsKanvasAgent $handler, string $binary, string $mimeType): string
    {
        $transcript = AttachmentDescriptionService::forHandler($handler, $this->agent)
            ->transcribeAudio($binary, $mimeType);

        return $transcript === ''
            ? 'The customer sent a voice note that could not be transcribed. '
                . 'Say you could not listen to it and ask them to type it.'
            : 'The customer sent a voice note. Transcript: ' . $transcript;
    }
}
