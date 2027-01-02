<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

use Baka\Support\Str;
use Kanvas\Intelligence\Agents\Enums\ConfirmationReplyEnum;
use Kanvas\Intelligence\Agents\Enums\ToolConfirmationResultEnum;
use Kanvas\Intelligence\Agents\Services\ToolConfirmationTokens;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;

trait RequiresTurnConfirmation
{
    use HasTurnContext;
    use ReportsToolOutcome;

    abstract protected function confirmingUserId(): int;

    /**
     * @param bool $stopsSomething the action itself cancels or switches something off, so "yes, cancel it" agrees
     */
    protected function requireConfirmation(
        string $action,
        array $arguments,
        ?string $confirmationToken,
        string $summary,
        bool $stopsSomething = false,
    ): ?array {
        if (! $this->hasTurnContext()) {
            return $this->denied(
                'This surface does not identify the conversation turn, so the action cannot be confirmed here.',
                ['executed' => false],
            );
        }

        $tokens = new ToolConfirmationTokens();
        $tool = $this->getName() . ':' . $action;

        $refusal = $this->personDidNotAgree(
            $tokens,
            $tool,
            $arguments,
            $stopsSomething,
        );

        if ($refusal !== null) {
            return $refusal;
        }

        // History between turns keeps the agent's words, not its tool results, so the token is gone by the turn
        // that confirms. Past the check above the person's own yes stands for it. A token that does come is
        // checked as it is: it may be for something else.
        if (Str::trimToNull($confirmationToken) === null && $this->personSaid !== null) {
            $confirmationToken = $tokens->pendingToken(
                $this->turnThreadId,
                $this->confirmingUserId(),
                $tool,
                $arguments,
            );
        }

        if ($confirmationToken !== null && $confirmationToken !== '') {
            $result = $tokens->consume(
                $confirmationToken,
                $this->turnThreadId,
                $this->turnId,
                $this->confirmingUserId(),
                $tool,
                $arguments,
            );

            if ($result === ToolConfirmationResultEnum::CONFIRMED) {
                return null;
            }

            if ($result === ToolConfirmationResultEnum::SAME_TURN) {
                return $this->denied(
                    'The confirmation came in the same turn as the preview. Nothing was done: show the summary, '
                    . 'end your turn and wait for the person to answer in a new message.',
                    ['executed' => false],
                );
            }
        }

        $token = $tokens->issue(
            $this->turnThreadId,
            $this->turnId,
            $this->confirmingUserId(),
            $tool,
            $arguments,
        );

        return [
            'success' => true,
            'executed' => false,
            'status' => 'confirmation_required',
            'summary' => $summary,
            'confirmation_token' => $token,
            'note' => 'NOTHING has been done yet. Show the summary to the person, end your turn and ask them to '
                . 'confirm. Only when they answer yes in a NEW message, call this tool again with the exact same '
                . 'arguments plus confirmation_token. A confirmation in this same turn is rejected.',
        ];
    }

    /**
     * A new message is not a yes by itself: "no" cancels what was shown, and an unclear answer leaves it waiting.
     *
     * @return array<string, mixed>|null
     */
    private function personDidNotAgree(
        ToolConfirmationTokens $tokens,
        string $tool,
        array $arguments,
        bool $stopsSomething,
    ): ?array {
        $shownIn = $tokens->previewedIn(
            $this->turnThreadId,
            $this->confirmingUserId(),
            $tool,
            $arguments
        );

        if ($this->personSaid === null || $shownIn === null || $shownIn === $this->turnId) {
            return null;
        }

        $reply = ConfirmationReplyEnum::read($this->personSaid, $stopsSomething);

        if ($reply === ConfirmationReplyEnum::YES) {
            return null;
        }

        if ($reply === ConfirmationReplyEnum::NO) {
            $tokens->forget(
                $this->turnThreadId,
                $this->confirmingUserId(),
                $tool,
                $arguments
            );

            return $this->denied(
                'The person said no, so nothing was done and the request is cancelled.',
                ['executed' => false],
                guidance: 'Say it was not done. Do not ask again unless they bring it up.'
            );
        }

        return $this->denied(
            'The person has not clearly said yes, so nothing was done. The request is still waiting.',
            ['executed' => false],
            guidance: 'Answer what they said, then ask them for a plain yes or no.'
        );
    }
}
