<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Services;

use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Contracts\AnswersThreadInbox;
use Kanvas\Intelligence\Agents\DataTransferObject\InboundPrompt;
use Throwable;

/**
 * What the person being answered writes while their turn runs. It lives in the worker and not in Redis, so
 * a turn that did not come from the inbox (a wake, a schedule) has none and never takes anyone's messages.
 */
final class RunningTurnInboxService
{
    /** @var list<InboundPrompt> */
    private array $joined = [];

    public function __construct(
        private readonly Apps $app,
        private readonly AgentThreadInboxService $inbox,
        private readonly string $group,
        private readonly AnswersThreadInbox $surface,
    ) {
    }

    public function takeWaiting(): ?InboundPrompt
    {
        $entries = $this->inbox->take($this->group);

        if ($entries === []) {
            return null;
        }

        try {
            $prompt = $this->surface->promptFrom($this->app, array_column($entries, 'message'));
        } catch (Throwable $e) {
            $this->inbox->putBack($entries);

            throw $e;
        }

        $this->joined[] = $prompt;

        return $prompt->isEmpty() ? null : $prompt;
    }

    /** The whole of what the turn answers: what opened it and everything that joined since. */
    public function answered(InboundPrompt $opening): InboundPrompt
    {
        return InboundPrompt::merge($opening, ...$this->joined);
    }
}
