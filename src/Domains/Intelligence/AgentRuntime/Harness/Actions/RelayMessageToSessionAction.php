<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\AgentHarness;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\HarnessTransport;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\PermissionDecisionEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\HarnessFactory;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\RunningTurnStatus;

/**
 * A person's message to a live session, delivered by what the session is doing: the answer to its
 * pending permission or question, otherwise a steer into the running turn. Shared by the factory chat
 * and by attended jobs, so both answer the same words the same way.
 *
 * Returns null for a state it does not handle (idle, starting, waiting on an extension): what that
 * means is the caller's — a chat starts its next turn, an attended job says it is busy.
 */
class RelayMessageToSessionAction
{
    private const array ALLOW_ONCE = ['yes', 'y', 'ok', 'once', 'allow', 'si', 'sí'];
    private const array ALLOW_ALWAYS = ['always', 'siempre'];
    private const array REJECT = ['no', 'n', 'reject', 'deny'];

    public function __construct(
        private readonly AgentTaskSession $session,
        private readonly string $text,
        private readonly ?HarnessTransport $transport = null,
    ) {
    }

    public function execute(): ?string
    {
        return match ($this->session->harnessStatus()) {
            HarnessStatusEnum::AWAITING_PERMISSION => $this->answerPermission(),
            HarnessStatusEnum::AWAITING_ANSWER => $this->answerQuestion(),
            HarnessStatusEnum::RUNNING => $this->steer(),
            default => null,
        };
    }

    private function steer(): string
    {
        $this->harness()->steer($this->session, $this->text);

        return RunningTurnStatus::recall($this->session) ?? 'Added to the current turn.';
    }

    private function answerPermission(): string
    {
        $harness = $this->harness();
        $pending = $harness->poll($this->session)->permissions[0] ?? null;

        if ($pending === null) {
            return $this->steerPastAStaleWait();
        }

        $decision = $this->decision();

        if ($decision === null) {
            return 'It is waiting for permission to run `' . $pending->describe() . '`. '
                . 'Reply **yes**, **always** or **no**.';
        }

        $harness->answerPermission($this->session, $pending->id, $decision);
        $this->session->markRunning();

        return match ($decision) {
            PermissionDecisionEnum::ONCE => 'Allowed once.',
            PermissionDecisionEnum::ALWAYS => 'Allowed for the rest of this chat.',
            PermissionDecisionEnum::REJECT => 'Refused.',
        };
    }

    private function answerQuestion(): string
    {
        $harness = $this->harness();
        $question = $harness->poll($this->session)->questions[0] ?? null;

        if ($question === null) {
            return $this->steerPastAStaleWait();
        }

        $harness->answerQuestion($this->session, $question->id, $this->text);
        $this->session->markRunning();

        return 'Answer sent.';
    }

    /**
     * The row says the agent is waiting until the next poll tick, after it was answered and moved on.
     * A message landing in that gap is meant for the running turn, not to be dropped.
     */
    private function steerPastAStaleWait(): string
    {
        $this->session->markRunning();

        return $this->steer();
    }

    /**
     * A one-word reply as it is meant: "Yes!", " stop." and "Sí" read as `yes`, `stop` and `sí`.
     */
    public static function word(string $text): string
    {
        return mb_strtolower(trim($text, " \t\n\r\0\x0B.!"));
    }

    private function decision(): ?PermissionDecisionEnum
    {
        $word = self::word($this->text);

        return match (true) {
            in_array($word, self::ALLOW_ONCE, true) => PermissionDecisionEnum::ONCE,
            in_array($word, self::ALLOW_ALWAYS, true) => PermissionDecisionEnum::ALWAYS,
            in_array($word, self::REJECT, true) => PermissionDecisionEnum::REJECT,
            default => null,
        };
    }

    private function harness(): AgentHarness
    {
        return HarnessFactory::forSession($this->session, $this->transport);
    }
}
