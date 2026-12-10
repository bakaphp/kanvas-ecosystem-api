<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\HarnessTransport;
use Kanvas\Intelligence\AgentRuntime\Harness\HarnessFactory;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Services\HeldChatMessages;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Ledger\Enums\EventStatusEnum;
use Kanvas\NervousSystem\Plan\Actions\PostPlanActivityMessageAction;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Project\Services\ProjectMentionTriggerService;
use Kanvas\Social\Messages\Models\Message;
use Throwable;

/**
 * A factory agent named on a plan is working on the Mac, not in Kanvas: what it is told goes into the run
 * it has going on that plan, as a message to the turn in progress. Its Kanvas chat has no model of its own
 * to answer with, and would keep the instruction away from the work.
 */
class DeliverMentionToFactoryRunJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public const string NOT_RUNNING = 'Nothing of mine is running on this plan, so this did not reach the factory '
        . 'Mac. Give me the work as a factory step and I will pick it up there.';

    public function __construct(
        public readonly Plan $plan,
        public readonly Agent $agent,
        public readonly Message $mention,
        private readonly ?HarnessTransport $transport = null,
    ) {
        $this->onQueue('coding');
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->agent->app);

        $run = AgentTaskSession::liveRunOn($this->plan, $this->agent);

        if ($run === null) {
            new PostPlanActivityMessageAction(
                $this->plan,
                self::NOT_RUNNING,
                author: $this->agent->user,
                replyTo: $this->mention,
            )->execute();

            $this->record('coding.mention.no_live_run', null, EventStatusEnum::INFO);

            return;
        }

        $text = new ProjectMentionTriggerService()->buildTrigger(
            $this->mention,
            sprintf(
                'A message on plan #%d "%s" about the work you are doing now:',
                $this->plan->getId(),
                $this->plan->title
            ),
        );

        try {
            $outcome = $this->deliver($run, $text);
        } catch (Throwable $e) {
            report($e);
            $this->record(
                'coding.mention.undelivered',
                $run,
                EventStatusEnum::ERROR,
                $e->getMessage()
            );

            return;
        }

        $this->record(
            'coding.mention.' . $outcome,
            $run,
            $outcome === 'run_ended' ? EventStatusEnum::ERROR : EventStatusEnum::INFO
        );
    }

    /**
     * A run still opening gets it with its first instruction, the way the coding chat holds a message:
     * its endpoint is saved before opencode has a session to steer.
     *
     * @return 'delivered'|'held'|'run_ended'
     */
    private function deliver(AgentTaskSession $run, string $text): string
    {
        $handedBack = HeldChatMessages::holdUnlessStarted($run, $text);

        if ($handedBack === null) {
            return 'held';
        }

        if ($handedBack === [] || ! $run->isLive()) {
            return 'run_ended';
        }

        HarnessFactory::forSession($run, $this->transport)->steer($run, implode("\n\n", $handedBack));

        return 'delivered';
    }

    private function record(
        string $event,
        ?AgentTaskSession $run,
        EventStatusEnum $status,
        ?string $error = null
    ): void {
        $this->plan->emitLedgerEvent($event, status: $status, payload: array_filter([
            'agent_id' => $this->agent->getId(),
            'message_id' => $this->mention->getId(),
            'session_id' => $run?->getId(),
            'error' => $error,
        ], fn (mixed $value): bool => $value !== null));
    }
}
