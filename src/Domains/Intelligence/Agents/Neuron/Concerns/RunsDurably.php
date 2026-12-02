<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Concerns;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis as RedisFacade;
use Kanvas\Intelligence\Agents\ChatHistory\SentAt;
use Kanvas\Intelligence\Agents\Enums\AgentRunConfigurationEnum;
use Kanvas\Intelligence\Agents\Neuron\Stores\KanvasMessageStore;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Events\AgentStartEvent;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Exceptions\ToolRunsExceededException;
use NeuronAI\Workflow\Events\Event;
use NeuronAI\Workflow\Executor\ExecutionRequest;
use NeuronAI\Workflow\Persistence\InMemoryPersistence;
use NeuronAI\Workflow\Persistence\PersistenceInterface;
use NeuronAI\Workflow\Persistence\RedisPersistence;
use NeuronAI\Workflow\WorkflowStatus;
use Override;
use Redis;

/**
 * The run kept outside the worker, and the turn a dead worker left behind resumed instead of restarted.
 * Requires the HasKanvasAgentBehavior properties.
 */
trait RunsDurably
{
    /**
     * Whether this agent type keeps its run in Redis so a turn killed with the worker (OOM, timeout,
     * deploy) resumes from its last committed step instead of restarting and repeating a write. The
     * type opts in; the app can only opt out.
     */
    protected function durableRuns(): bool
    {
        return false;
    }

    protected function durableRunsActive(): bool
    {
        return $this->durableRuns()
            && $this->app !== null
            && $this->app->getBool(AgentRunConfigurationEnum::DURABLE_RUNS->value, default: true);
    }

    /**
     * Redis is already the queue and cache store, and the v4 adapter needs the phpredis client: with
     * any other client the run stays in memory, as it does for every agent that does not opt in.
     */
    #[Override]
    protected function persistence(): PersistenceInterface
    {
        if (! $this->durableRunsActive()) {
            return new InMemoryPersistence();
        }

        $client = RedisFacade::connection()->client();

        if (! $client instanceof Redis) {
            Log::warning('Durable agent runs need the phpredis client; falling back to in-memory runs', [
                'client' => $client::class,
            ]);

            return new InMemoryPersistence();
        }

        return new RedisPersistence($client, 'kanvas:agent-run:');
    }

    /**
     * A plain start would sweep a dead run and replay its tools from the first; recovery asks the engine
     * to continue that exact run, by id, and the engine refuses while another worker's lease is fresh.
     * Only the same inbound message is recovered: a different message is a new turn, whatever was left
     * behind.
     */
    public function recoverInterruptedRun(Message $inbound): ?AgentState
    {
        if (! $this->durableRunsActive()) {
            return null;
        }

        $run = $this->inspect();

        if ($run === null || ! in_array($run->status, [WorkflowStatus::Failed, WorkflowStatus::Running], true)) {
            return null;
        }

        if (! self::sameTurn($run->startEvent, $inbound)) {
            return null;
        }

        $store = $this->resolveMessageStore();
        $transcript = $store instanceof KanvasMessageStore ? $store : null;

        // The engine drops the prompt once the first inference commits, so a resumed request is what
        // the store loads. Without the prompt it ends on the agent's previous reply, which Gemini
        // refuses (KANVAS-ECOSYSTEM-6TX), or answers an older message. That turn starts over instead,
        // and a tool the dead worker already ran runs again.
        if ($transcript?->holdsTurnPrompt() === false && $this->inboundMessageIds === []) {
            return null;
        }

        $transcript?->resumeInterruptedTurn();

        // Only this run reads the dead turn's tool rounds: a refused resume falls through to a plain
        // chat() on the same store, which is a new turn and must load the transcript as text.
        try {
            $state = $this->run(
                ExecutionRequest::start($this->getStartEvent(), $run->runId, recoverFailed: true)
            );
        } catch (ToolRunsExceededException $e) {
            // The engine counts the failed batch again from the state its step started with, so a run
            // that spent its tool budget dies on it again at every resume (KANVAS-ECOSYSTEM-706).
            Log::warning('Durable agent run spent its tool budget; starting the turn over', [
                'thread_id' => $this->getThreadId(),
                'run_id' => $run->runId,
                'error' => $e->getMessage(),
            ]);

            return null;
        } finally {
            $transcript?->resumeInterruptedTurn(false);
        }

        return $state instanceof AgentState ? $state : null;
    }

    private static function sameTurn(Event $start, Message $inbound): bool
    {
        if (! $start instanceof AgentStartEvent || $start->messages === []) {
            return false;
        }

        $last = $start->messages[array_key_last($start->messages)];

        if (! $last instanceof Message) {
            return false;
        }

        // A redelivered question is dated when it is redelivered, so the two differ by their stamp alone.
        return SentAt::withoutStamps((string) $last->getContent())
            === SentAt::withoutStamps((string) $inbound->getContent());
    }
}
