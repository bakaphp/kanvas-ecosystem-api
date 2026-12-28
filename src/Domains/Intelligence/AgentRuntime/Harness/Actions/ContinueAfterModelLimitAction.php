<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Kanvas\Connectors\OpenCode\DataTransferObject\CodingModel;
use Kanvas\Connectors\OpenCode\Services\CodingModelResolver;
use Kanvas\Connectors\OpenCode\Support\CodingModelLimits;
use Kanvas\Intelligence\AgentRuntime\Harness\Concerns\PostsSessionActivity;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\AgentHarness;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\SessionEndedException;
use Kanvas\Intelligence\AgentRuntime\Harness\HarnessFactory;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;

/**
 * A subscription model that reached its plan limit does not end the job: the same runtime session goes on with
 * the next model the agent has, or waits for the plan to reset when there is none.
 */
class ContinueAfterModelLimitAction
{
    use PostsSessionActivity;

    private const string PROMPT = 'Continue the task from exactly where it stopped. Do not redo work that is '
        . 'already in the workspace.';

    /** Longer than a plan's weekly reset, so a wait is announced once. */
    private const int ANNOUNCED_FOR_DAYS = 8;

    public function __construct(
        private readonly AgentTaskSession $session,
        private readonly HarnessTick $tick,
        private readonly ?AgentHarness $harness = null,
    ) {
    }

    /**
     * Not for the paid backup: an API key out of credit has no reset to wait for.
     */
    public static function appliesTo(AgentTaskSession $session, HarnessTick $tick): bool
    {
        return $tick->limitedUntil !== null
            && $session->usesSubscription()
            && $session->provider === CodingModelResolver::SUBSCRIPTION_PROVIDER
            && $session->agent !== null
            && new CodingModelResolver($session->app, $session->agent)->usesSubscription();
    }

    /**
     * False while the job waits for the plan to reset.
     *
     * @throws SessionEndedException
     */
    public function execute(): bool
    {
        $agent = $this->session->agent;
        $limitedUntil = Carbon::createFromTimestamp((int) $this->tick->limitedUntil);
        CodingModelLimits::remember($agent, (string) $this->session->model, $limitedUntil);

        $resolver = new CodingModelResolver($this->session->app, $agent);
        $next = $resolver->availableModel();
        $resetsAt = $this->localTime($resolver->planResetsAt() ?? $limitedUntil);

        if ($next !== null) {
            $this->continueOn($next, $resetsAt);
        } elseif (Cache::add($this->waitKey(), true, now()->addDays(self::ANNOUNCED_FOR_DAYS))) {
            $this->tell('Every model of the ChatGPT plan is used up. This job waits and continues by itself at '
                . $resetsAt . '.');
        }

        $this->session->status = HarnessStatusEnum::RUNNING->value;
        $this->session->error_message = null;
        $this->session->touchHeartbeat();
        $this->session->saveOrFail();

        return $next !== null;
    }

    private function continueOn(CodingModel $next, string $resetsAt): void
    {
        $previous = $this->session->model;
        $this->session->provider = $next->provider;
        $this->session->model = $next->id;

        $harness = $this->harness ?? HarnessFactory::forSession($this->session);
        $harness->switchModel($this->session);
        $harness->ask($this->session, self::PROMPT);

        // A cancel during the switch found the old turn already over, and nothing to interrupt.
        if ($this->session->endedElsewhere()) {
            $harness->stop($this->session);
            $this->session->assertNotEndedElsewhere();
        }

        // The limited turn is accounted for: left in view, its error would end the job on the next poll.
        $this->session->turn_offset = $this->tick->closedTurns;

        if ($next->provider === CodingModelResolver::PAID_BACKUP_PROVIDER) {
            $this->tell('The ChatGPT plan ran out. This job continues on the API key with ' . $next->id
                . ', and new jobs return to the plan at ' . $resetsAt . '.');
        } elseif ($next->id !== $previous) {
            $this->say($previous . ' reached its plan limit. This job continues on ' . $next->id . '.');
        }
    }

    /**
     * Money or a long wait: whoever asked for the job hears it, not only its plan.
     */
    private function tell(string $text): void
    {
        $this->say($text);
        $this->postToChat($this->session, $text);
    }

    private function say(string $text): void
    {
        $this->postToPlan($this->session, '⏳ ' . $text, 'coding_model_limit');
    }

    private function localTime(Carbon $time): string
    {
        return $time->copy()
            ->setTimezone($this->session->company?->getTimezoneOrUtc() ?? 'UTC')
            ->format('M j, g:i A T');
    }

    private function waitKey(): string
    {
        return 'coding-model-wait:' . $this->session->getId() . ':' . $this->tick->limitedUntil;
    }
}
