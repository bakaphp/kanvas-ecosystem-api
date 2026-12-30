<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Support;

use Baka\Support\Str;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;

/**
 * The review a repository asks of every job before its push (`CodingRecipe::$review`), and how far this job got.
 */
final readonly class CodingReview
{
    private const string INSTRUCTIONS = 'coding_review_instructions';
    private const string STATE = 'coding_review_state';
    private const string PROBLEM = 'coding_review_problem';

    private const string RUNNING = 'running';
    private const string DONE = 'done';
    private const string CUT_SHORT = 'cut_short';

    private function __construct(
        private AgentTaskSession $session,
    ) {
    }

    public static function of(AgentTaskSession $session): self
    {
        return new self($session);
    }

    public function remember(string $instructions): void
    {
        $this->session->set(self::INSTRUCTIONS, $instructions);
    }

    public function instructions(): ?string
    {
        return Str::trimToNull((string) $this->session->get(self::INSTRUCTIONS));
    }

    /** Only work that is pushed to a branch, and once per job. */
    public function isDue(): bool
    {
        return $this->session->branch !== null
            && $this->session->expectsChanges()
            && ! $this->session->isAttended()
            && $this->state() === null
            && $this->instructions() !== null;
    }

    public function isRunning(): bool
    {
        return $this->state() === self::RUNNING;
    }

    public function isDone(): bool
    {
        return $this->state() === self::DONE;
    }

    /** The work was finished before the review began, so it is still pushed, and says it was not reviewed. */
    public function wasCutShort(): bool
    {
        return $this->state() === self::CUT_SHORT;
    }

    public function start(): void
    {
        $this->session->set(self::STATE, self::RUNNING);
    }

    public function finish(): void
    {
        $this->session->set(self::STATE, self::DONE);
    }

    public function cutShort(string $problem): void
    {
        $this->session->set(self::PROBLEM, $problem);
        $this->session->set(self::STATE, self::CUT_SHORT);
    }

    public function report(): ?string
    {
        return match ($this->state()) {
            self::DONE => '🔍 Reviewed before the push.',
            self::CUT_SHORT => '⚠️ Review not completed: ' . $this->session->get(self::PROBLEM),
            default => null,
        };
    }

    private function state(): ?string
    {
        return Str::trimToNull((string) $this->session->get(self::STATE));
    }
}
