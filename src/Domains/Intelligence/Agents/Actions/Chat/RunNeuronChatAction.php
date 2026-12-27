<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions\Chat;

use Aws\BedrockRuntime\Exception\BedrockRuntimeException;
use Closure;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\LeadChannelService;
use Kanvas\Intelligence\Agents\Contracts\ConversesWithCustomer;
use Kanvas\Intelligence\Agents\Exceptions\AgentModelUnavailableException;
use Kanvas\Intelligence\Agents\Exceptions\AgentReplyCutOffException;
use Kanvas\Intelligence\Agents\Exceptions\AgentTurnCancelledException;
use Kanvas\Intelligence\Agents\Exceptions\ProviderContentBlockedException;
use Kanvas\Intelligence\Agents\Exceptions\UnknownToolRunsExceededException;
use Kanvas\Intelligence\Agents\Helpers\ChatHelper;
use Kanvas\Intelligence\Agents\Helpers\ConversationUsageSqlHelper;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentConversationMessage;
use Kanvas\Intelligence\Agents\Neuron\Contracts\BehavesAsKanvasAgent;
use Kanvas\Intelligence\Agents\Neuron\Middleware\BoundToolResultsMiddleware;
use Kanvas\Intelligence\Agents\Neuron\Stores\ConversationMessageStore;
use Kanvas\Intelligence\Agents\Neuron\Streaming\AgentChatStreamAdapter;
use Kanvas\Intelligence\Agents\Services\AgentTurnCancellationService;
use Kanvas\Intelligence\Agents\Services\AgentTurnTimingService;
use Kanvas\Intelligence\Agents\Services\ArtifactBlockService;
use Kanvas\Intelligence\Agents\Services\AttachmentBudgetService;
use Kanvas\Intelligence\Agents\Services\AttachmentDescriptionService;
use Kanvas\Intelligence\Agents\Services\AttachmentFetchService;
use Kanvas\Intelligence\Agents\Services\LlmHttpRetryService;
use Kanvas\Intelligence\Agents\Services\NeuronResponderProviderFallback;
use Kanvas\Intelligence\Agents\Services\UnbackedRecordClaimsService;
use Kanvas\Intelligence\Services\KanvasConversationStore;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Users\Models\Users;
use NeuronAI\Agent\Agent as NeuronAgent;
use NeuronAI\Agent\AgentState;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\RunInFlightException;
use NeuronAI\Exceptions\ToolRunsExceededException;
use NeuronAI\Observability\ObservabilityEvent;
use NeuronAI\Workflow\Workflow;
use Throwable;

class RunNeuronChatAction
{
    /**
     * How long a turn waits for a lease held by another run on its thread. An inbound turn typically
     * settles in well under this; the lease itself runs 600 s, far too long to hold a worker for.
     */
    private const int THREAD_BUSY_WAIT_SECONDS = 150;

    private const int THREAD_BUSY_POLL_SECONDS = 5;

    /**
     * A run whose worker died mid-turn (a deploy restart, an OOM kill) never commits again, so its lease
     * sits where the last step left it and every retry on the thread is refused until it expires. The
     * next start then supersedes it (RunsDurably starts with recoverFailed), so a turn that finds the
     * lease ending within this many seconds waits for it instead of failing.
     */
    private const int DEAD_LEASE_RECOVERY_SECONDS = 300;

    /** Claude and Gemini name it `max_tokens`, the OpenAI-shaped providers `length`. */
    public const array OUTPUT_LIMIT_STOP_REASONS = [
        'max_tokens',
        'length',
    ];

    public const string CUT_OFF_FALLBACK = 'My answer got too long and was cut off before I could send any of '
        . 'it. Ask me for it in smaller parts, or as a file.';

    /** 401 and 403 are a key Bedrock will not take, 404 a model it does not serve to this account. */
    private const array BEDROCK_SETUP_FAULT_STATUSES = [
        401,
        403,
        404,
    ];

    private int $threadWaitSeconds = 0;

    private bool $endedOnToolBudget = false;

    private bool $endedOnFallback = false;

    private AgentTurnTimingService $timing;

    /** @var list<string> */
    private array $executedToolCalls = [];

    /**
     * @param list<string> $media Attachment URLs (image/audio/PDF/text/CSV) sent natively as content blocks.
     */
    public function __construct(
        protected readonly Agent $agent,
        protected readonly ?Session $session,
        protected readonly string $message,
        protected readonly Apps $app,
        protected readonly Users $user,
        protected readonly mixed $handler,
        protected readonly array $media = [],
        /**
         * Prose answers a failed turn only when a human reads it. A caller whose reply feeds a
         * pipeline wants the exception — the newsroom published the apology as an article once
         * already (KANVAS-ECOSYSTEM-691).
         */
        protected readonly bool $fallbackOnFailure = true,
        /**
         * Builds the channel a live turn is pushed to as it is written. What streams is provisional: the
         * cut-off check, artifact rendering and the failure fallback all act on the finished reply, so
         * the persisted reply and its broadcast stay the record.
         */
        protected readonly ?Closure $streamTo = null,
        protected readonly bool $yieldsToRunningTurn = false,
    ) {
    }

    public function execute(): string
    {
        $sessionId = $this->session?->uuid ?? '';

        // A caller that skips the kernel (RespondToMentionJob, DraftCustomerUpdateAction) gets the session as
        // its thread, the kernel's own choice when there is no source channel.
        if ($this->handler instanceof BehavesAsKanvasAgent && $this->handler->getThreadId() === null) {
            $this->handler->setThreadId($this->session?->uuid ?? Str::uuid()->toString());
        }

        if ($this->handler instanceof BehavesAsKanvasAgent) {
            $this->handler->setTurnId(Str::uuid()->toString(), $this->message);
        }

        // Agents whose chatHistory already records each turn (ConversationMessageStore) must not also
        // logTurn here — that writes a second, parallel conversation. Agents on the rollup store write
        // their history to Social messages, so they keep logTurn as their only conversation record.
        $selfRecords = $this->handler instanceof BehavesAsKanvasAgent
            && $this->handler->persistsTurnsToConversationStore();

        $allowStructuredText = ! $this->handler instanceof ConversesWithCustomer;
        $budget = new AttachmentBudgetService();

        // A stop that arrives after the turn ends must not cancel the next one, so the flag is cleared
        // on every exit; the thread is the key the cancel mutation and the middleware share.
        $threadId = $this->handler instanceof BehavesAsKanvasAgent ? $this->handler->getThreadId() : null;

        $this->timing = new AgentTurnTimingService();
        if ($this->handler instanceof Workflow) {
            $this->handler->subscribe(ObservabilityEvent::class, $this->timing);
        }

        $gaveWay = false;

        try {
            return $this->runTurn($sessionId, $selfRecords, $allowStructuredText, $budget);
        } catch (RunInFlightException $e) {
            $gaveWay = $this->yieldsToRunningTurn;

            throw $e;
        } finally {
            // A stop on the thread is meant for the run this turn gave way to.
            if ($threadId !== null && ! $gaveWay) {
                AgentTurnCancellationService::clear($threadId);
            }

            $this->timing->logIfSlow($this->agent, $this->threadWaitMs(), [
                'session_id' => $sessionId,
                'thread_id' => $threadId,
                'handler' => $this->handler::class,
            ]);
        }
    }

    private function runTurn(
        string $sessionId,
        bool $selfRecords,
        bool $allowStructuredText,
        AttachmentBudgetService $budget
    ): string {
        $userMessage = $this->openTurn($this->message);
        foreach ($this->media as $attachment) {
            $binary = AttachmentFetchService::fetch($attachment);

            if ($binary === null) {
                $userMessage->addContent(
                    new TextContent(AttachmentFetchService::unavailableNote($attachment))
                );

                continue;
            }

            $mimeType = FilesystemServices::detectMimeTypeFromBytes($binary);

            if ($this->handler instanceof BehavesAsKanvasAgent && $this->needsTranscript($this->handler, $mimeType)) {
                if ($budget->admits($attachment, strlen($binary))) {
                    $userMessage->addContent(new TextContent($this->voiceNoteText($this->handler, $binary, $mimeType)));
                }

                continue;
            }

            $block = AttachmentDescriptionService::contentBlockFor($binary, $mimeType, allowStructuredText: $allowStructuredText);
            if ($block !== null && $budget->admitsBlock($attachment, $block)) {
                $userMessage->addContent($block);
            }
        }

        $overBudget = $budget->skippedNote();
        if ($overBudget !== null) {
            $userMessage->addContent(new TextContent($overBudget));
        }

        $toolCalls = [];
        $toolResults = [];
        $usage = [];

        try {
            if ($this->handler instanceof BehavesAsKanvasAgent) {
                $this->handler->setAiProvider(
                    new NeuronResponderProviderFallback()->wrap(
                        $this->handler->getProvider(),
                        $this->agent,
                    ),
                );
            }

            // chat() runs the whole turn, so a provider error (e.g. Gemini blocking the content)
            // surfaces here, inside the try, and never bubbles as a 500.
            $state = $this->chatOnceTheThreadSettles($userMessage);
            $this->timing->mark('chat-returned');
            $responseMessage = $state->getMessage() ?? new AssistantMessage('');
            [$toolCalls, $toolResults, $usage] = $this->extractTurnTelemetry($state, $responseMessage);
            $this->endedOnToolBudget = BoundToolResultsMiddleware::exhausted($state);
            $this->executedToolCalls = BoundToolResultsMiddleware::executedCalls($state);

            if ($this->cutOffBeforeAnyText($responseMessage)) {
                throw new AgentReplyCutOffException(
                    (string) $responseMessage->getMetadata('stop_reason'),
                    $responseMessage->getUsage()?->outputTokens,
                );
            }
        } catch (AgentTurnCancelledException $e) {
            // The person stopped it: no fallback, no report, no turn logged. The message row is kept
            // for the transcript but leaves the model's window, so the resend is answered alone.
            if ($this->handler instanceof BehavesAsKanvasAgent) {
                $this->handler->discardTurn($userMessage);
            }

            Log::info('Neuron chat turn cancelled on request', [
                'agent_id' => $this->agent->getId(),
                'session_id' => $sessionId,
                'thread_id' => $e->threadId,
            ]);

            throw $e;
        } catch (Throwable $e) {
            // Not a failed turn: the caller keeps the message and runs it once the thread is free.
            if ($this->yieldsToRunningTurn && $e instanceof RunInFlightException) {
                throw $e;
            }

            $fallback = $this->humanizedFallback($e);

            // Logged on both paths: report() only captures Issues, and a rethrown failure is reported
            // by a caller that no longer knows which agent, session or handler it came from.
            Log::error('Neuron chat turn failed', [
                'agent_id' => $this->agent->getId(),
                'apps_id' => $this->app->getId(),
                'companies_id' => $this->agent->companies_id,
                'users_id' => $this->user->getId(),
                'session_id' => $sessionId,
                'handler' => $this->handler::class,
                'exception' => $e::class,
                'error' => $e->getMessage(),
                'file' => $e->getFile() . ':' . $e->getLine(),
                'fallback_on_failure' => $this->fallbackOnFailure,
                'fallback' => $fallback,
            ]);

            // A failed turn is logged as one: a caller that rethrows delivers nothing, so the transcript
            // must not carry the fallback as if the agent had said it (the AP mailbox showed "I ran into a
            // hiccup" replies to emails nobody answered, KANVAS-ECOSYSTEM-6JE).
            if (! $selfRecords) {
                new KanvasConversationStore()->logTurn(
                    userId: $this->user->getId(),
                    sessionId: $sessionId,
                    agentClass: get_class($this->handler),
                    userMessage: $this->message,
                    assistantResponse: $this->fallbackOnFailure ? $fallback : '',
                    agentId: $this->agent->getId(),
                    participant: KanvasConversationStore::participantFor($this->session, $this->user, $this->agent),
                    status: AgentConversationMessage::STATUS_FAILED,
                    meta: ['error' => $e::class, 'message' => $e->getMessage()],
                );
            }

            // The caller reports what it rethrows, so the turn is never counted twice.
            if (! $this->fallbackOnFailure) {
                throw $e;
            }

            // A safety block is the provider judging the content, not a fault to fix — the person is told why instead.
            if (! $e instanceof ProviderContentBlockedException) {
                report($e);
            }

            $this->endedOnFallback = true;

            return $fallback;
        }

        $thisTurn = [$responseMessage];
        [$content, $unbacked, $stateClaim] = $this->assessReply(
            $responseMessage,
            $thisTurn,
            $toolCalls,
            $toolResults
        );

        $this->timing->mark('reply-assessed');

        // A reply naming records no tool returned, or denying earlier work or declaring work done with no tool to back
        // it, is answered once more with a correction before anyone reads it; only a repeat reaches the person, flagged.
        // The draft and the correction are this turn's own words, so neither counts as evidence for the ids they repeat.
        $correction = $this->correctionFor($unbacked, $stateClaim);
        if ($correction !== null && $this->handler instanceof BehavesAsKanvasAgent) {
            $thisTurn[] = $correction;
            $retried = $this->retryWithCorrection($correction);

            if ($retried !== null) {
                if ($selfRecords) {
                    ConversationMessageStore::hideReply($responseMessage);
                }

                $responseMessage = $retried->getMessage() ?? new AssistantMessage('');
                [$retryCalls, $retryResults, $retryUsage] = $this->extractTurnTelemetry($retried, $responseMessage);
                $toolCalls = [...$toolCalls, ...$retryCalls];
                $toolResults = [...$toolResults, ...$retryResults];
                foreach ($retryUsage as $key => $count) {
                    $usage[$key] = ($usage[$key] ?? 0) + $count;
                }
                $this->endedOnToolBudget = $this->endedOnToolBudget || BoundToolResultsMiddleware::exhausted($retried);
                $this->executedToolCalls = [...$this->executedToolCalls, ...BoundToolResultsMiddleware::executedCalls($retried)];

                $thisTurn[] = $responseMessage;
                [$content, $unbacked, $stateClaim] = $this->assessReply(
                    $responseMessage,
                    $thisTurn,
                    $toolCalls,
                    $toolResults
                );
            }
        }

        $content = $this->flagUnverified($content, $unbacked, $stateClaim);

        if ($selfRecords && $content !== (string) $responseMessage->getContent()) {
            ConversationMessageStore::replaceReplyContent($responseMessage, $content);
        }

        if (! $selfRecords) {
            // Record the model the agent resolved to so the daily rollup can price the
            // turn — Neuron doesn't surface the model on the response itself.
            if ($this->handler instanceof BehavesAsKanvasAgent) {
                $usage['model'] = $this->handler->resolvedModelName();
            }

            new KanvasConversationStore()->logTurn(
                userId: $this->user->getId(),
                sessionId: $sessionId,
                agentClass: get_class($this->handler),
                userMessage: $this->message,
                assistantResponse: ChatHelper::extractTextFromResponse($content),
                agentId: $this->agent->getId(),
                toolCalls: $toolCalls,
                toolResults: $toolResults,
                usage: $usage,
                participant: KanvasConversationStore::participantFor($this->session, $this->user, $this->agent),
            );
        }

        $this->timing->mark('turn-logged');

        // Idempotent backfill so EntityRollupMessageStore (entity-keyed query)
        // sees every channel message on the next turn.
        $this->backfillChannelMessagesToLead();
        $this->timing->mark('channel-backfilled');

        return $content;
    }

    /**
     * True when the turn stopped because it spent its tool-output budget, not because the agent was done.
     */
    public function endedOnToolBudget(): bool
    {
        return $this->endedOnToolBudget;
    }

    /**
     * @return list<string>
     */
    public function executedToolCalls(): array
    {
        return $this->executedToolCalls;
    }

    /**
     * True when the turn failed and its answer is the fallback copy, not anything the agent said.
     */
    public function endedOnFallback(): bool
    {
        return $this->endedOnFallback;
    }

    /**
     * A durable run holds a lease on its thread while it executes, and a second inbound on the same
     * thread, two emails minutes apart on one AP mailbox, arrives while the first is still answering.
     * Neuron refuses the second with RunInFlightException (KANVAS-ECOSYSTEM-6JE). The lease is not a
     * fault: the turn waits for the thread to settle and runs then, so the second message is answered
     * with the first reply in its history instead of failing the webhook. Recovery of a dead run is
     * refused the same way while its lease is fresh, so it waits inside the same loop.
     */
    private function chatOnceTheThreadSettles(UserMessage $userMessage): AgentState
    {
        $waited = 0;

        while (true) {
            try {
                return $this->recoverOrStart($userMessage);
            } catch (RunInFlightException $e) {
                if ($this->yieldsToRunningTurn) {
                    throw $e;
                }

                $limit = $this->leaseEndsWithin($e, self::DEAD_LEASE_RECOVERY_SECONDS)
                    ? self::THREAD_BUSY_WAIT_SECONDS + self::DEAD_LEASE_RECOVERY_SECONDS
                    : self::THREAD_BUSY_WAIT_SECONDS;

                if ($waited >= $limit) {
                    throw $e;
                }

                if ($waited === 0) {
                    Log::info('Agent thread busy; waiting for the running turn to settle', [
                        'agent_id' => $this->agent->getId(),
                        'thread_id' => $e->workflowId,
                        'run_id' => $e->runId,
                    ]);
                }

                $this->pause(self::THREAD_BUSY_POLL_SECONDS);
                $waited += self::THREAD_BUSY_POLL_SECONDS;
                $this->threadWaitSeconds = $waited;
            }
        }
    }

    /**
     * A redelivered turn whose first attempt died with its worker is continued, not restarted, so no
     * write runs twice.
     */
    private function recoverOrStart(UserMessage $userMessage): AgentState
    {
        $recovered = $this->handler instanceof BehavesAsKanvasAgent
            ? $this->handler->recoverInterruptedRun($userMessage)
            : null;

        if ($recovered !== null) {
            return $recovered;
        }

        if ($this->streamTo === null || ! $this->handler instanceof NeuronAgent) {
            return $this->handler->chat($userMessage);
        }

        $this->handler
            ->setStreamAdapter(static fn (): AgentChatStreamAdapter => new AgentChatStreamAdapter())
            ->setChannel($this->streamTo);

        return $this->handler->chat($userMessage, stream: true);
    }

    private function leaseEndsWithin(RunInFlightException $e, int $seconds): bool
    {
        return $e->leaseExpiresAt !== null && $e->leaseExpiresAt - time() <= $seconds;
    }

    /**
     * Time spent waiting for another run's lease, kept apart so the turn metric measures the agent and
     * not the lock.
     */
    public function threadWaitMs(): int
    {
        return $this->threadWaitSeconds * 1000;
    }

    protected function pause(int $seconds): void
    {
        Sleep::for($seconds)->seconds();
    }

    /**
     * The reply as the person will read it, plus what in it nothing backs: record ids no tool returned, and a
     * denial or completion stated with no tool call.
     *
     * @param list<Message> $thisTurn
     * @param list<array<string, mixed>> $toolCalls
     * @param list<array<string, mixed>> $toolResults
     * @return array{0: string, 1: list<string>, 2: ?string}
     */
    private function assessReply(
        Message $reply,
        array $thisTurn,
        array $toolCalls,
        array $toolResults
    ): array {
        $content = $this->presentable($reply, $toolResults);

        return [
            $content,
            $this->unbackedClaims($content, $thisTurn, $toolResults),
            new UnbackedRecordClaimsService()->unverifiedStateClaim($content, $toolCalls),
        ];
    }

    /**
     * A block the client cannot draw costs the reader the whole card, and a block no tool returned can show a
     * record that does not exist, so both are removed and the prose kept.
     *
     * @param list<array<string, mixed>> $toolResults
     */
    private function presentable(Message $reply, array $toolResults): string
    {
        $artifacts = new ArtifactBlockService();

        return $artifacts->stripUnissuedBlocks($artifacts->stripInvalidBlocks($reply->getContent() ?? ''), $toolResults);
    }

    /**
     * Never fails the turn: a check that cannot run reports and lets the reply through.
     *
     * @param list<Message> $thisTurn the model's own words this turn, which back nothing
     * @param list<array<string, mixed>> $toolResults
     * @return list<string>
     */
    private function unbackedClaims(string $content, array $thisTurn, array $toolResults): array
    {
        try {
            return new UnbackedRecordClaimsService()->find($content, $this->evidence($thisTurn, $toolResults));
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * Every user turn this action sends is built here, so each goes out the way its store replays it.
     */
    private function openTurn(string $text): UserMessage
    {
        return $this->handler instanceof BehavesAsKanvasAgent
            ? $this->handler->openTurn($text)
            : new UserMessage($text);
    }

    /**
     * @param list<string> $unbacked
     */
    private function correctionFor(array $unbacked, ?string $stateClaim): ?UserMessage
    {
        $claims = new UnbackedRecordClaimsService();

        return match (true) {
            $unbacked !== [] => $this->openTurn(
                $claims->correction($unbacked, hasAttachment: $this->media !== [])
            ),
            $stateClaim !== null => $this->openTurn($claims->stateClaimCorrection($stateClaim)),
            default => null,
        };
    }

    /**
     * One more model round with the correction as a private user turn (the person never typed it); the model sees
     * its own draft and the correction. A retry that fails leaves the original reply to be flagged.
     */
    private function retryWithCorrection(UserMessage $correction): ?AgentState
    {
        Log::warning('Agent reply is not backed by the conversation; retrying with a correction', [
            'agent_id' => $this->agent->getId(),
            'session_id' => $this->session?->getId(),
            'correction' => $correction->getContent(),
        ]);

        $this->handler->setPrivateUserTurn(true);

        try {
            return $this->chatOnceTheThreadSettles($correction);
        } catch (Throwable $e) {
            report($e);

            return null;
        } finally {
            $this->handler->setPrivateUserTurn(false);
        }
    }

    private function cutOffBeforeAnyText(Message $reply): bool
    {
        $stopReason = strtolower((string) $reply->getMetadata('stop_reason'));

        return in_array($stopReason, self::OUTPUT_LIMIT_STOP_REASONS, true)
            && trim((string) $reply->getContent()) === '';
    }

    /**
     * A record the reply still names, or a denial or completion it still states, after the correction is flagged
     * where a staff member reads it, and logged; a customer never sees the flag.
     *
     * @param list<string> $unbacked
     */
    private function flagUnverified(string $content, array $unbacked, ?string $stateClaim): string
    {
        if ($unbacked === [] && $stateClaim === null) {
            return $content;
        }

        Log::warning('Agent reply is not backed by the conversation', [
            'agent_id' => $this->agent->getId(),
            'session_id' => $this->session?->getId(),
            'records' => $unbacked,
            'state_claim' => $stateClaim,
        ]);

        if ($this->agent->conversesWithCustomer()) {
            return $content;
        }

        $claims = new UnbackedRecordClaimsService();

        return rtrim($content) . "\n\n" . ($unbacked !== [] ? $claims->warning($unbacked) : $claims->stateClaimWarning($stateClaim));
    }

    /**
     * Everything that could back a claim: the person's message, this turn's tool results and the thread the model
     * read, earlier cards included as markers with their ids. This turn's own drafts and corrections are left out.
     *
     * @param list<Message> $thisTurn
     * @param list<array<string, mixed>> $toolResults
     */
    private function evidence(array $thisTurn, array $toolResults): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $history = method_exists($this->handler, 'getChatHistory') ? $this->handler->getChatHistory()->getMessages() : [];

        return implode("\n", [
            $this->message,
            (string) json_encode($toolResults, $flags),
            ...array_map(
                fn (Message $message): string => self::isOneOf($message, $thisTurn) ? '' : (string) json_encode($message, $flags),
                $history
            ),
        ]);
    }

    /**
     * The history holds its own copies, so a message is matched by id or by role and text, not by instance.
     *
     * @param list<Message> $messages
     */
    private static function isOneOf(Message $message, array $messages): bool
    {
        foreach ($messages as $candidate) {
            if ($message === $candidate
                || ($message->getId() !== '' && $message->getId() === $candidate->getId())
                || ($message->getRole() === $candidate->getRole() && $message->getContent() === $candidate->getContent())) {
                return true;
            }
        }

        return false;
    }

    private function humanizedFallback(Throwable $e): string
    {
        // A prospect talks to a persona (Sales, Receptionist): any system wording — a hiccup, an
        // overloaded AI, a safety filter — breaks it. The real cause is still logged and reported.
        if ($this->agent->conversesWithCustomer()) {
            return 'What do you mean?';
        }

        if ($this->isDuplicateEntryError($e)) {
            return "It looks like that already exists — I didn't create a duplicate. Let me know if you'd "
                . 'like me to look into it or handle it a different way.';
        }

        // Narrowing the request does not give the agent a tool it was never given.
        if ($e instanceof UnknownToolRunsExceededException) {
            return 'I kept reaching for a tool I do not have, so I could not finish that. '
                . 'Ask me again, and if it keeps happening this agent is missing a tool it needs.';
        }

        // Any tool can trip the run budget, not just the people lookups — a reporting tool looping on an
        // empty date range hits it too (KANVAS-ECOSYSTEM-682).
        // Named: what ran out may be a screenshot in the middle of a desktop task, not a lookup.
        if ($e instanceof ToolRunsExceededException) {
            $tool = preg_match('/^Tool (\S+) has been executed too many times/', $e->getMessage(), $match) === 1
                ? $match[1]
                : null;

            return ($tool !== null ? 'I used ' . $tool . ' as many times as one turn allows' : 'I hit the limit of '
                . 'how many times one turn may use a tool') . ', so I stopped before finishing. Ask me to carry on '
                . 'and I will continue from where I am; if it was a search, an exact name, email or date range helps.';
        }

        // Asking again in the same words is cut at the same place; a smaller ask or a file is what fits.
        if ($e instanceof AgentReplyCutOffException) {
            return self::CUT_OFF_FALLBACK;
        }

        // Rephrasing doesn't help: the blocked content stays in the history and every later turn is refused too.
        if ($e instanceof ProviderContentBlockedException) {
            return "I can't respond to this conversation — the AI provider's content safety filter blocked it. "
                . 'This is an automatic check on their side, so sending it again will be blocked too. '
                . 'Starting a new conversation without the flagged content should work.';
        }

        // Nothing about the request was wrong, so telling the person to rephrase sends them to fix
        // something that is not broken — and inviting a hand-off escalates a wait to a human. The
        // model was busy; the only useful instruction is to ask again.
        if ($this->isProviderOverloaded($e)) {
            return 'The AI service is overloaded right now — that is on their side, not yours. '
                . 'Ask me the same thing again in a moment and it should go through.';
        }

        // Bedrock refused the key or the model itself (KANVAS-ECOSYSTEM-707, a model the AWS account was
        // never cleared for). Rephrasing and retrying both fail the same way until an admin fixes the setup.
        if ($this->isProviderSetupProblem($e)) {
            return 'I cannot answer right now: the AI model this agent is set to use is not available to it. '
                . 'That is a setup problem, not something in your message, so asking again will not help. '
                . "An admin needs to check the agent's model and the AI provider account.";
        }

        // Named, because the caller is often another agent or an app, and "a hiccup" sends it looking
        // everywhere but the agent's own model setup.
        $unavailable = $this->causeOf($e, AgentModelUnavailableException::class);

        if ($unavailable !== null) {
            return 'I cannot answer right now: this agent has no AI model it can use. That is a setup problem, '
                . 'not something in your message, so asking again will not help. An admin needs to fix it: '
                . $unavailable->getMessage();
        }

        return 'I ran into a hiccup processing that. Could you try rephrasing, '
            . 'or let me know if you want me to hand off to a human?';
    }

    /**
     * A transient fault at the model provider rather than a fault in the request.
     *
     * Keyed on the HTTP status, because the provider's prose varies and is truncated by the time it
     * reaches a log ("This model is currently experiencing high demand"). 429 is a rate limit, 408 is
     * Bedrock's model timeout, and every 5xx covers the rest — Gemini's 503 and Anthropic's 529 alike —
     * and the same request would survive a retry in all of them. The failover chain reads the same list.
     */
    private function isProviderOverloaded(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (! $current instanceof RequestException || ! $current->hasResponse()) {
                continue;
            }

            if (LlmHttpRetryService::isTransientStatus($current->getResponse()->getStatusCode())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Read off the Bedrock exception only: a Guzzle 404 in a failed turn can be a tool's own request,
     * and blaming the model for it would send an admin to fix a setup that works.
     */
    private function isProviderSetupProblem(Throwable $e): bool
    {
        $bedrock = $this->causeOf($e, BedrockRuntimeException::class);

        return $bedrock !== null && in_array($bedrock->getStatusCode(), self::BEDROCK_SETUP_FAULT_STATUSES, true);
    }

    private function isDuplicateEntryError(Throwable $e): bool
    {
        return $this->causeOf($e, UniqueConstraintViolationException::class) !== null;
    }

    /**
     * The first exception of that class in the chain, the outermost first.
     *
     * @template T of Throwable
     *
     * @param class-string<T> $class
     *
     * @return T|null
     */
    private function causeOf(Throwable $e, string $class): ?Throwable
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof $class) {
                return $current;
            }
        }

        return null;
    }

    private function backfillChannelMessagesToLead(): void
    {
        if ($this->session === null) {
            return;
        }

        $freshSession = $this->session->fresh();
        if ($freshSession === null || $freshSession->entity_namespace !== Lead::class || $freshSession->entity_id === null) {
            return;
        }

        $lead = Lead::find($freshSession->entity_id);
        $channel = $freshSession->channel;

        if ($lead === null || $channel === null) {
            return;
        }

        // An AI Assist or Notes session is staff talking about the lead; copying that channel onto
        // the lead and people channels would put internal chatter in the customer-facing thread.
        if ($channel->isInternalChannel()) {
            return;
        }

        $histories = new LeadChannelService();

        foreach ($channel->messages()->get() as $message) {
            $histories->recordOnLeadAndPerson($message, $lead, $this->user);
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
        $transcript = AttachmentDescriptionService::forHandler($handler, $this->agent)->transcribeAudio($binary, $mimeType);

        return $transcript === ''
            ? 'The customer sent a voice note that could not be transcribed. Say you could not listen to it and ask them to type it.'
            : 'The customer sent a voice note. Transcript: ' . $transcript;
    }

    /**
     * Walk this turn's intermediate steps (tool calls + their results) plus the
     * final assistant message, returning aggregated telemetry for persistence.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: array<string, int>}
     */
    private function extractTurnTelemetry(AgentState $state, Message $finalMessage): array
    {
        $toolCalls = [];
        $toolResults = [];
        $usage = ['input_tokens' => 0, 'output_tokens' => 0, 'cache_read' => 0, 'cache_write' => 0];
        $seenFinal = false;

        $accumulate = function (Message $m) use (&$toolCalls, &$toolResults, &$usage): void {
            if ($m instanceof ToolCallMessage) {
                foreach ($m->getToolCalls() as $call) {
                    $toolCalls[] = $call->jsonSerialize();
                }
            }
            if ($m instanceof ToolResultMessage) {
                foreach ($m->getToolCalls() as $call) {
                    $toolResults[] = $call->jsonSerialize();
                }
            }
            foreach (ConversationUsageSqlHelper::neuronUsageRow($m) as $key => $count) {
                $usage[$key] = ($usage[$key] ?? 0) + $count;
            }
        };

        foreach ($state->getSteps() as $step) {
            $accumulate($step);
            if ($step === $finalMessage) {
                $seenFinal = true;
            }
        }

        if (! $seenFinal) {
            $accumulate($finalMessage);
        }

        return [$toolCalls, $toolResults, array_filter($usage)];
    }
}
