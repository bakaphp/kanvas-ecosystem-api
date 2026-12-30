<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions\Chat;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\CodingChatSettingEnum;
use Kanvas\Intelligence\Agents\Actions\TrackAgentUsageAction;
use Kanvas\Intelligence\Agents\DataTransferObject\InboundPrompt;
use Kanvas\Intelligence\Agents\Events\AgentChatResponseEvent;
use Kanvas\Intelligence\Agents\Exceptions\AgentProviderException;
use Kanvas\Intelligence\Agents\Exceptions\AgentReplySkippedException;
use Kanvas\Intelligence\Agents\Helpers\AgentChatBroadcastChannel;
use Kanvas\Intelligence\Agents\Laravel\KanvasLaravelAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Contracts\BehavesAsKanvasAgent;
use Kanvas\Intelligence\Agents\Services\AgentTurnResponse;
use Kanvas\Intelligence\Agents\Services\RunningTurnInboxService;
use Kanvas\Intelligence\Sessions\Actions\PersistChatTurnToSocialAction;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Support\AnsweringTurn;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * Single in-process entry point for "agent answers a message." Routes on $agent
 * to Runtime (OpenClaw / Hermes), Laravel, or Neuron (default). Tenant
 * (app + company) comes from $agent — agents are bound to one tenant.
 *
 * Connector callers pass sourceChannel + sourceMessage + persistConversation=false
 * so Neuron threads by entity (cross-channel rollup) and the connector owns
 * outbound persistence.
 */
class AgentChatKernel
{
    protected ?Message $persistedReply = null;

    protected ?RunNeuronChatAction $neuronRun = null;

    /**
     * @param list<string> $images Image URLs the model can take natively on every backend.
     * @param list<string> $documents Non-image native attachment URLs (audio / PDF) — sent natively
     *                                only to the in-process backends (Neuron, Laravel); the runtime
     *                                backend keeps them URL-in-prompt (it rejects non-image uploads).
     * @param list<Filesystem> $attachments Freshly uploaded files to attach to the persisted user Message.
     * @param list<int> $burstMessageIds Social messages represented in the combined inbound prompt.
     * @param Plan|null $answersAskerOf The plan whose asker the caller posts this turn's reply to.
     * @param bool $yieldsToRunningTurn Throw RunInFlightException at once on a busy thread; the caller runs it later.
     * @param list<string> $requestIds The userChat requests this turn answers, echoed on its broadcast.
     * @param RunningTurnInboxService|null $inbox What the person writes while the turn runs.
     */
    public function __construct(
        protected readonly Agent $agent,
        protected readonly ?Session $session,
        protected readonly string $message,
        protected readonly Users $user,
        protected readonly array $images = [],
        protected readonly array $attachments = [],
        protected readonly ?Lead $currentLead = null,
        protected readonly ?Channel $sourceChannel = null,
        protected readonly ?Message $sourceMessage = null,
        protected readonly bool $persistConversation = true,
        protected readonly array $documents = [],
        protected readonly array $additionalTools = [],
        protected readonly bool $privateUserTurn = false,
        protected readonly bool $fallbackOnFailure = true,
        protected readonly bool $rendersArtifacts = false,
        protected readonly array $burstMessageIds = [],
        protected readonly bool $unattended = false,
        protected readonly ?Users $conversationHuman = null,
        protected readonly bool $streams = false,
        protected readonly bool $outsideContent = false,
        protected readonly ?Plan $answersAskerOf = null,
        protected readonly bool $yieldsToRunningTurn = false,
        protected readonly array $requestIds = [],
        protected readonly ?RunningTurnInboxService $inbox = null,
    ) {
    }

    /**
     * Every attachment the in-process backends (Neuron, Laravel) can send natively: images plus the
     * audio/PDF documents. The runtime backend deliberately gets only $images.
     *
     * @return list<string>
     */
    protected function nativeMedia(): array
    {
        return array_values([...$this->images, ...$this->documents]);
    }

    /** Read after the run: what opened the turn, plus whatever joined it. */
    private function answered(): InboundPrompt
    {
        $opening = new InboundPrompt(
            text: $this->message,
            images: array_values($this->images),
            documents: array_values($this->documents),
            attachments: $this->attachments,
            requestIds: $this->requestIds,
        );

        return $this->inbox?->answered($opening) ?? $opening;
    }

    public function persistedReply(): ?Message
    {
        return $this->persistedReply;
    }

    public function execute(): string
    {
        // Outside the try below on purpose: that catch rewraps everything as AgentProviderException,
        // which would strip the ShouldntReport/SilentWorkflowException markers and report the skip.
        if (! $this->agent->is_active) {
            throw new AgentReplySkippedException(
                sprintf('Agent %d is deactivated', $this->agent->getId())
            );
        }

        // A turn with no text and nothing attached has nothing to answer, and Gemini refuses it outright:
        // a user content whose only part is empty text is ignored, so the request ends on the previous
        // model turn and comes back 400 "Requests ending with a model turn are not supported"
        // (KANVAS-ECOSYSTEM-6QC, a connector delivering an empty body).
        if (trim($this->message) === '' && $this->nativeMedia() === [] && $this->attachments === []) {
            throw new AgentReplySkippedException(
                sprintf('Empty inbound message for agent %d: nothing to answer', $this->agent->getId())
            );
        }

        $startTime = microtime(true);
        $sessionId = $this->session?->uuid ?? '';

        $turn = new AnsweringTurn($this->agent, $this->personReading(), $this->answersAskerOf);

        try {
            $response = $turn->run(fn (): string => $this->runHandler());
        } catch (Throwable $e) {
            $turn->settle(replied: false);

            throw AgentProviderException::fromThrowable($e, $this->agent);
        }

        $threadWaitMs = $this->neuronRun?->threadWaitMs() ?? 0;
        $durationMs = max(0.0, (microtime(true) - $startTime) * 1000.0 - $threadWaitMs);

        // The broadcast carries the Social message id, which clients fetch by when the reply is too big
        // for Pusher, so persistence comes first. Usage bookkeeping is nobody's wait: it runs after
        // the person has the reply.
        if ($this->persistConversation) {
            $this->persistConversationToSocial($response);
        }

        $turn->settle(replied: ! $this->endedOnFallback() && ! AgentTurnResponse::isNoOp($response));

        // A private turn is one nobody typed. Whatever drove it delivers the reply itself, so broadcasting
        // here would show the driving prompt as a chat message and the reply twice.
        if (! $this->privateUserTurn) {
            $this->broadcastChatResponse($sessionId, $response);
        }

        $this->trackUsage(
            $response,
            $durationMs,
            $sessionId,
            $threadWaitMs,
        );

        return $response;
    }

    private function personReading(): ?Users
    {
        return $this->unattended || $this->privateUserTurn || $this->outsideContent
            ? null
            : $this->conversationHuman ?? $this->user;
    }

    /**
     * True when the turn stopped because it spent its tool-output budget, not because the agent was done.
     * Only the Neuron backend bounds tool output, so every other backend reads false.
     */
    public function endedOnToolBudget(): bool
    {
        return $this->neuronRun?->endedOnToolBudget() ?? false;
    }

    /**
     * @return list<string>
     */
    public function executedToolCalls(): array
    {
        return $this->neuronRun?->executedToolCalls() ?? [];
    }

    /**
     * True when the turn failed and its answer is the fallback copy. Only the Neuron backend falls
     * back; every other backend rethrows, so it reads false.
     */
    public function endedOnFallback(): bool
    {
        return $this->neuronRun?->endedOnFallback() ?? false;
    }

    public function agent(): Agent
    {
        return $this->agent;
    }

    public function session(): ?Session
    {
        return $this->session;
    }

    public function user(): Users
    {
        return $this->user;
    }

    /**
     * userChat's response contract promises a non-null message + channel, so failures here
     * propagate rather than getting swallowed — a half-persisted turn is a real bug to surface.
     */
    protected function persistConversationToSocial(string $response): void
    {
        if ($this->session === null) {
            return;
        }

        $prompt = $this->answered();
        $this->persistedReply = new PersistChatTurnToSocialAction(
            session: $this->session,
            agent: $this->agent,
            app: $this->agent->app,
            company: $this->agent->company,
            user: $this->user,
            userMessage: $prompt->text,
            assistantResponse: $response,
            images: $prompt->images,
            attachments: $prompt->attachments,
            currentLead: $this->currentLead,
            documents: $prompt->documents,
        )->execute();
    }

    protected function runHandler(): string
    {
        // Ahead of every backend: the agent's chat is then a terminal for the opencode factory, and no
        // model of the agent's own reads the message.
        if (CodingChatSettingEnum::isEnabledFor($this->agent)) {
            return new RunCodingChatAction(
                agent: $this->agent,
                session: $this->session,
                message: $this->message,
                user: $this->user,
            )->execute();
        }

        // A wake or a driven turn is not the person talking, so it never reaches their job.
        if ($this->session !== null && ! $this->unattended && ! $this->privateUserTurn) {
            $relayed = new RelayToAttendedJobAction(
                agent: $this->agent,
                conversation: $this->session,
                message: $this->message,
            )->execute();

            if ($relayed !== null) {
                return $relayed;
            }
        }

        if ($this->agent->isContainerRuntime()) {
            return new RunRuntimeChatAction(
                agent: $this->agent,
                session: $this->session,
                message: $this->message,
                user: $this->user,
                images: $this->images,
                // Forwarded, not dropped: a wake job injects the board toolset here, and a hosted
                // agent that silently loses it replies "I've marked it done" while the task never
                // moves.
                additionalTools: $this->additionalTools,
            )->execute();
        }

        $handlerClass = $this->agent->type?->handlerClass();

        if ($handlerClass === null) {
            throw new ValidationException(sprintf(
                'Agent %d cannot run: agent_type %s has no valid handler set (got %s). '
                . 'Set agent_types.handler to a class implementing the agent runtime contract.',
                $this->agent->getId(),
                (string) ($this->agent->agent_type_id ?? 'null'),
                $handlerClass === null ? 'null' : "'{$handlerClass}'",
            ));
        }

        $handler = new $handlerClass();

        if ($handler instanceof KanvasLaravelAgent) {
            $handler->setConfiguration(
                agent: $this->agent,
                entity: $this->session?->entity(),
                app: $this->agent->app,
                company: $this->agent->company,
            );

            return new RunLaravelAgentChatAction(
                agent: $this->agent,
                session: $this->session,
                message: $this->message,
                app: $this->agent->app,
                company: $this->agent->company,
                user: $this->user,
                handler: $handler,
                media: $this->nativeMedia(),
            )->execute();
        }

        $entity = $this->session?->entity();

        $handler->setConfiguration(
            agent: $this->agent,
            entity: $entity,
            user: $this->user,
        );

        if ($handler instanceof BehavesAsKanvasAgent) {
            $handler->setThreadId($this->threadId($entity));
            $handler->setSession($this->session);
            $handler->setCurrentLead($this->currentLead);
            $handler->setInboundMessageId($this->sourceMessage?->getId(), $this->burstMessageIds);
            // Plumb the turn's attachment URLs so the conversation history can persist a reference
            // for describing — the handler itself only ever sees the base64 content blocks.
            $handler->setTurnMedia($this->nativeMedia());
            $handler->setPrivateUserTurn($this->privateUserTurn);
            $handler->setUnattendedTurn($this->unattended);
            $handler->setOutsideContentTurn($this->outsideContent);
            if ($this->conversationHuman !== null) {
                $handler->setConversationHuman($this->conversationHuman);
            }
            $handler->setRendersArtifacts($this->rendersArtifacts);
        }

        if ($this->additionalTools !== [] && $handler instanceof BehavesAsKanvasAgent) {
            $handler->addTool($this->additionalTools);
        }

        $this->neuronRun = new RunNeuronChatAction(
            agent: $this->agent,
            session: $this->session,
            message: $this->message,
            app: $this->agent->app,
            user: $this->user,
            handler: $handler,
            media: $this->nativeMedia(),
            fallbackOnFailure: $this->fallbackOnFailure,
            streamTo: $this->streams && $this->session !== null
                ? AgentChatBroadcastChannel::streamFor($this->agent, $this->session->uuid)
                : null,
            yieldsToRunningTurn: $this->yieldsToRunningTurn,
            inbox: $this->inbox,
        );

        return $this->neuronRun->execute();
    }

    /**
     * Neuron refuses to run an unbound agent: the thread is the conversation's address, and later the
     * key of its durable run. userChat (no source channel) keys it on the session, one per chat window.
     * A channel turn keys it on the record the session is about, so a lead talked to over SMS, email
     * and WhatsApp has one address — the cross-channel rollup is the design intent of
     * EntityRollupMessageStore, and that store never narrows its load by this id.
     */
    protected function threadId(?Model $entity): string
    {
        return self::threadIdFor($this->session, $this->sourceChannel !== null ? $entity : null);
    }

    public static function threadIdFor(?Session $session, ?Model $entity): string
    {
        return $entity !== null
            ? self::entityThreadId($entity)
            : $session?->uuid ?? Str::uuid()->toString();
    }

    public static function entityThreadId(Model $entity): string
    {
        $uuid = $entity->getAttribute('uuid');

        return is_string($uuid) && $uuid !== ''
            ? $uuid
            : 'entity:' . $entity::class . ':' . $entity->getKey();
    }

    protected function trackUsage(
        string $response,
        float $durationMs,
        string $sessionId,
        int $threadWaitMs = 0,
    ): void {
        new TrackAgentUsageAction(
            agent: $this->agent,
            app: $this->agent->app,
            company: $this->agent->company,
            message: $this->answered()->text,
            response: $response,
            durationMs: $durationMs,
            sessionId: $sessionId,
            userId: $this->user->getId(),
            threadWaitMs: $threadWaitMs,
        )->execute();
    }

    protected function broadcastChatResponse(string $sessionId, string $response): void
    {
        // Best-effort: broadcasting is a live-update nicety. The reply is already computed and
        // persisted, so a Pusher/subscription outage must NEVER crash the chat turn (otherwise a
        // transient broadcast failure surfaces to the client as a 500 "Internal server error").
        try {
            $prompt = $this->answered();
            AgentChatResponseEvent::dispatch(
                $this->agent,
                $sessionId,
                $prompt->text,
                $response,
                $this->persistedReply,
                $prompt->requestIds,
            );

            // The `agentChatResponse` Lighthouse subscription duplicated the event above onto the
            // same Pusher connection while costing a queued broadcast job per turn plus Redis
            // subscriber storage, and no client consumed it. Disabled here, in
            // DeliverScheduledMessageToChannelAction, and in the schema — re-enable all three
            // together. Needs `Nuwave\Lighthouse\Execution\Utils\Subscription` and the
            // `Baka\Traits\LimitsBroadcastPayload` trait imported back on this class.
            //
            // Subscription::broadcast('agentChatResponse', [
            //     'agent_id' => $this->agent->getId(),
            //     'agent_name' => $this->agent->name,
            //     'session_id' => $sessionId,
            //     'message_id' => $this->persistedReply?->getId(),
            //     ...$this->limitBroadcastPayloadSet([
            //         'message' => $this->message,
            //         'response' => $response,
            //     ]),
            // ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
