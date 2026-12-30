<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\ChatHistory;

use Kanvas\Intelligence\Agents\Neuron\Middleware\KanvasSummarization;
use Kanvas\Intelligence\Agents\Neuron\Middleware\ReadsThreadInboxMiddleware;
use NeuronAI\Chat\History\HistoryTrimmer;
use NeuronAI\Chat\Messages\ContentBlocks\ContentBlockInterface;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;
use Override;

/**
 * Turns the messages a store loaded, plus the turn being added, into the sequence a provider accepts:
 * consecutive same-role turns folded into one, leading non-user turns dropped, then the stock token
 * cut. The agent runs this on every addMessage(), so the live inbound turn folds into a trailing turn
 * the same way a loaded one does.
 *
 * The fold refuses to duplicate. A turn can reach the history twice — written once by the store's own
 * persist hook and once by the canonical writer for that surface (a connector's outbound,
 * PersistChatTurnToSocialAction) — and the two copies are identical. Concatenating them puts
 * `"reply\n\nreply"` in the model's context and the model learns to send its replies twice. Keep the
 * longer copy when one contains the other; only genuinely different turns concatenate.
 *
 * A fold shortens the list without dropping a turn, so a count-based archive would stamp the wrong rows;
 * the survivor records the ids it absorbed and KanvasChatHistory archives by identity instead.
 */
final class KanvasHistoryTrimmer extends HistoryTrimmer
{
    public const string FOLDED_IDS = '__folded';

    /** TokenCounter's default; the fold cap is expressed in the window's own unit. */
    private const int CHARS_PER_TOKEN = 4;

    public static function make(): self
    {
        return new self(new KanvasTokenCounter());
    }

    /**
     * The window is a history budget (ModelContextWindowService reserves the prompt and the tool output
     * on their own), so the history is measured by its content. The stock checkpoints read the
     * provider's prompt count, which also carries the instructions and every tool schema: an agent with
     * 35K tokens of tool schemas reads as over a 50K window after one short turn, so it trims every
     * turn and summarizes every tool round.
     *
     * @param Message[] $messages
     * @return array<int, array{index: int, tokens: int}>
     */
    #[Override]
    protected function getCheckpoints(array $messages): array
    {
        return [];
    }

    /**
     * @param Message[] $messages
     * @return Message[]
     */
    #[Override]
    public function trim(array $messages, int $contextWindow): array
    {
        // tokensOf() measures with PHP_INT_MAX, where the product would overflow to a float.
        $windowOverflows = $contextWindow > PHP_INT_MAX / self::CHARS_PER_TOKEN;
        $folded = self::fold(array_values($messages), $windowOverflows ? null : $contextWindow * self::CHARS_PER_TOKEN);
        $trimmed = parent::trim($folded, $contextWindow);
        $summary = self::summaryIn($folded);

        if ($summary === null || self::summaryIn($trimmed) !== null) {
            return $trimmed;
        }

        // The cut takes the oldest rows, and the summary is the oldest row: the compressed past. Losing
        // it to make room is losing the one thing the trim was meant to keep, so it rides on top of the
        // cut, folded into the first kept turn; the overshoot is one summary, well inside the reserves.
        $this->totalTokens += $this->tokenCounter->count($summary);

        return self::fold([$summary, ...$trimmed]);
    }

    /** Cutting at a message that joined a running turn would keep the correction and drop the question. */
    #[Override]
    protected function isUserMessage(Message $message): bool
    {
        return parent::isUserMessage($message) && ! ReadsThreadInboxMiddleware::joinedRunningTurn($message);
    }

    /**
     * A message that joined a running turn sits after a tool result, where the stock check allows only the
     * assistant. Providers that do not take it there get it reshaped by their own mapper.
     *
     * @param Message[] $messages
     */
    #[Override]
    protected function validateAlternation(array $messages): void
    {
        parent::validateAlternation(ReadsThreadInboxMiddleware::withoutJoined($messages));
    }

    /**
     * @param list<Message> $messages
     */
    private static function summaryIn(array $messages): ?Message
    {
        foreach ($messages as $message) {
            if ($message->getMetadata(KanvasSummarization::SUMMARY_FLAG) === true) {
                return $message;
            }
        }

        return null;
    }

    /**
     * A user turn the provider never answered leaves its row behind, and the next turn folds onto it.
     * The cut never touches the live turn, so with no cap a project heartbeat whose prompt is a whole
     * context bundle grew by one bundle per failed wake until Gemini refused the request
     * (KANVAS-ECOSYSTEM-6JD). Past `$maxMergedChars` the newer turn replaces the older one instead,
     * and the older row, absent from the survivors, is archived by the history.
     *
     * @param list<Message> $messages
     * @return list<Message>
     */
    public static function fold(array $messages, ?int $maxMergedChars = null): array
    {
        $folded = [];

        foreach ($messages as $message) {
            $last = end($folded) ?: null;

            if ($last !== null && self::foldable($last, $message) && $last->getRole() === $message->getRole()) {
                if (self::fitsTogether($last, $message, $maxMergedChars)) {
                    self::merge($last, $message);
                } else {
                    $folded[array_key_last($folded)] = $message;
                }

                continue;
            }

            $folded[] = $message;
        }

        while ($folded !== [] && $folded[0]::class !== UserMessage::class) {
            array_shift($folded);
        }

        return array_values($folded);
    }

    private static function fitsTogether(Message $into, Message $from, ?int $maxMergedChars): bool
    {
        return $maxMergedChars === null
            || mb_strlen((string) $into->getContent()) + mb_strlen((string) $from->getContent()) <= $maxMergedChars;
    }

    private static function foldable(Message $a, Message $b): bool
    {
        foreach ([$a, $b] as $message) {
            if ($message instanceof ToolCallMessage || $message instanceof ToolResultMessage) {
                return false;
            }
        }

        return true;
    }

    /**
     * setContents() resets the block list to a single TextContent, so the media blocks (image / PDF /
     * audio) of both turns are captured first and re-attached. Otherwise an attachment on the folded-in
     * turn — a PDF on an incoming @mention — is silently dropped and the model answers "I can't see the
     * file" even though the runner built the content block.
     */
    private static function merge(Message $into, Message $from): void
    {
        $media = [...self::mediaBlocks($into), ...self::mediaBlocks($from)];

        $into->setContents(self::coalesce((string) $into->getContent(), (string) $from->getContent()));
        $into->addMetadata(self::FOLDED_IDS, [
            ...(array) ($into->getMetadata(self::FOLDED_IDS) ?? []),
            $from->getId(),
            ...(array) ($from->getMetadata(self::FOLDED_IDS) ?? []),
        ]);

        foreach ($media as $block) {
            $into->addContent($block);
        }
    }

    /**
     * @return list<ContentBlockInterface>
     */
    private static function mediaBlocks(Message $message): array
    {
        return array_values(array_filter(
            $message->getContentBlocks(),
            static fn (ContentBlockInterface $block): bool => ! $block instanceof TextContent,
        ));
    }

    private static function coalesce(string $existing, string $incoming): string
    {
        // Compared undated: the same turn loaded from two rows, or once from its row and once as the
        // live prompt, differs only by its stamp.
        $a = trim(SentAt::withoutStamps($existing));
        $b = trim(SentAt::withoutStamps($incoming));

        if ($b === '' || $a === $b || ($a !== '' && str_contains($a, $b))) {
            return $existing;
        }

        if ($a === '' || str_contains($b, $a)) {
            return $incoming;
        }

        return $existing . "\n\n" . $incoming;
    }
}
