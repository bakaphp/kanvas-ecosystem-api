<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Apps\Models\Apps;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\Chat\AgentChatKernel;
use Kanvas\Intelligence\Agents\Enums\AgentTurnStatusEnum;
use Kanvas\Intelligence\Agents\Events\AgentChatCancelledEvent;
use Kanvas\Intelligence\Agents\Events\AgentChatFailedEvent;
use Kanvas\Intelligence\Agents\Exceptions\AgentReplySkippedException;
use Kanvas\Intelligence\Agents\Exceptions\AgentTurnCancelledException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * Runs one chat turn off the request thread: a turn that fans out over a list costs an LLM
 * round-trip per item and dies on the 120s request cap as a 504, while a worker gets 3750s.
 * The kernel still persists and broadcasts, so the client sees it exactly as on the sync path.
 *
 * Media rides as URLs + Filesystem ids, not a Spatie DTO — see the "never queue a Spatie Data DTO
 * holding Eloquent models" rule in CLAUDE.md.
 */
class ProcessAgentChatTurnJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    /** Never retried: a turn's tool calls have real side effects (leads created, emails sent). */
    public int $tries = 1;

    /**
     * @param list<string> $images
     * @param list<string> $documents
     * @param list<int> $attachmentIds Filesystem ids for files uploaded with this turn.
     * @param int|null $questionId The question, when it was saved before the turn was queued (AI Assist).
     */
    public function __construct(
        public readonly Apps $app,
        public readonly Agent $agent,
        public readonly Session $session,
        public readonly Users $user,
        public readonly string $message,
        public readonly array $images = [],
        public readonly array $documents = [],
        public readonly array $attachmentIds = [],
        public readonly ?int $currentLeadId = null,
        public readonly bool $streams = false,
        public readonly ?int $questionId = null,
    ) {
        $this->onQueue('agent-chat');
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        // `??` for a turn queued before the property existed, as with `streams` below.
        $questionId = $this->questionId ?? null;
        $isAiAssist = $this->session->isAiAssist();

        try {
            $kernel = new AgentChatKernel(
                agent: $this->agent,
                session: $this->session,
                message: $this->message,
                user: $this->user,
                images: $this->images,
                attachments: $this->resolveAttachments(),
                currentLead: $this->resolveCurrentLead(),
                sourceMessage: $questionId !== null ? Message::getById($questionId, $this->app) : null,
                documents: $this->documents,
                // Only userChat queues this job, and its reply lands in the admin chat. An AI Assist
                // reply lands in the apps, where an older version would show a card as raw JSON.
                rendersArtifacts: ! $isAiAssist,
                // A turn queued before this property existed unserializes without it, and reading an
                // uninitialized typed property fails the turn; `??` reads it safely.
                streams: $this->streams ?? false,
            );
            $reply = $kernel->execute();
        } catch (AgentReplySkippedException) {
            // A deactivated agent is not a failed turn, so the chat gets no error banner — it simply
            // never answers. report() would be a no-op here anyway, but the event would not. A question
            // already in the feed is different: every screen showing it is waiting for an answer.
            if ($questionId !== null) {
                $this->rememberHowItEnded($questionId, AgentTurnStatusEnum::FAILED);
                AgentChatFailedEvent::dispatch($this->agent, $this->session->uuid, $questionId);
            }

            return;
        } catch (AgentTurnCancelledException) {
            $this->rememberHowItEnded($questionId, AgentTurnStatusEnum::STOPPED);
            AgentChatCancelledEvent::dispatch($this->agent, $this->session->uuid, $questionId);

            return;
        } catch (Throwable $e) {
            report($e);

            $this->rememberHowItEnded($questionId, AgentTurnStatusEnum::FAILED);
            AgentChatFailedEvent::dispatch($this->agent, $this->session->uuid, $questionId);

            return;
        }

        // Outside the try: the turn has already been saved and shown, so a failure to queue the follow-up
        // must not tell the chat that this turn failed. AI Assist gets one reply per question: the
        // follow-up is posted without `from_me`, which its feed draws as the customer's message.
        if (! $isAiAssist) {
            ContinueAgentTurnJob::dispatchIfCutShort($kernel, $reply);
        }
    }

    /**
     * On the question itself, before the end is announced: whoever reopens the feed heard no event, and
     * would wait for an answer that is not coming. Nobody edited the message, so no rule runs for it.
     */
    private function rememberHowItEnded(?int $questionId, AgentTurnStatusEnum $status): void
    {
        if ($questionId === null) {
            return;
        }

        rescue(function () use ($questionId, $status): void {
            $question = Message::getById($questionId, $this->app);
            $question->withoutWorkflows(fn () => $question->addMessage(['turn_status' => $status->value]));
        });
    }

    /**
     * @return list<Filesystem>
     */
    private function resolveAttachments(): array
    {
        if ($this->attachmentIds === []) {
            return [];
        }

        return Filesystem::query()
            ->fromApp($this->app)
            ->whereIn('id', $this->attachmentIds)
            ->get()
            ->all();
    }

    private function resolveCurrentLead(): ?Lead
    {
        if ($this->currentLeadId === null) {
            return null;
        }

        return Lead::getByIdFromCompanyApp(
            $this->currentLeadId,
            $this->agent->company,
            $this->app
        );
    }
}
