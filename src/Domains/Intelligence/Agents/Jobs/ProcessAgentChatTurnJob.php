<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\CodingChatSettingEnum;
use Kanvas\Intelligence\Agents\Actions\Chat\AnswerThreadInboxAction;
use Kanvas\Intelligence\Agents\Actions\Chat\AnswerUserChatMessagesAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\AgentThreadInboxService;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Users\Models\Users;

/**
 * Runs one chat turn off the request thread: a turn that fans out over a list costs an LLM
 * round-trip per item and dies on the 120s request cap as a 504, while a worker gets 3750s.
 * The kernel still persists and broadcasts, so the client sees it exactly as on the sync path. A
 * message sent while the chat's last turn still runs waits in the thread's inbox.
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
        public readonly ?string $requestId = null,
    ) {
        $this->onQueue('agent-chat');
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        $inbox = new AgentThreadInboxService($this->session->uuid, $this->agent->getId());
        $inbox->push(
            $this->inboxGroup(),
            [
                'agent_id' => $this->agent->getId(),
                'session_id' => $this->session->getId(),
                'user_id' => $this->user->getId(),
                'message' => $this->message,
                'images' => $this->images,
                'documents' => $this->documents,
                'attachment_ids' => $this->attachmentIds,
                'lead_id' => $this->currentLeadId,
                // A turn queued before these properties existed unserializes without them, and reading an
                // uninitialized typed property fails the turn; `??` reads them safely.
                'streams' => $this->streams ?? false,
                'request_id' => $this->requestId ?? null,
            ]
        );

        new AnswerThreadInboxAction($this->app, $inbox, AnswerUserChatMessagesAction::class)->execute();
    }

    /** A coding chat reads its commands at the start of a message: joined to another one, `/stop` is lost. */
    private function inboxGroup(): string
    {
        return CodingChatSettingEnum::isEnabledFor($this->agent)
            ? (string) Str::ulid()
            : $this->user->getId() . ':' . (string) $this->currentLeadId;
    }
}
