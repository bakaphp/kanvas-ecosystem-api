<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Sessions\Actions;

use Baka\Support\Str;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Intelligence\Agents\Enums\AgentMessageTypeEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\AiChatMessagePayload;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Kanvas\Users\Models\Users;

/**
 * The person's half of a chat turn. PersistChatTurnToSocialAction writes it with the reply once the
 * agent has answered; an AI Assist session saves it first, so teammates see it while the agent works.
 *
 * On AI Assist it carries the flags the apps put on a rep's own message (`from_me`, `from_human`), so
 * an installed older version draws it as the rep's.
 */
class SaveChatQuestionAction
{
    /**
     * @param list<string> $images
     * @param list<Filesystem> $attachments
     * @param list<string> $documents
     * @param string|null $clientRef The id the client gave its own pending copy, to swap it for this one.
     */
    public function __construct(
        protected readonly Session $session,
        protected readonly Agent $agent,
        protected readonly Users $user,
        protected readonly string $message,
        protected readonly array $images = [],
        protected readonly array $attachments = [],
        protected readonly array $documents = [],
        protected readonly ?string $clientRef = null,
    ) {
    }

    /**
     * Saved, linked to the session's record and announced, without the channel's rule: the turn that
     * follows is the answer.
     */
    public function execute(): Message
    {
        $question = $this->create();
        $entity = $this->session->entity();

        if ($entity !== null) {
            $question->addEntity($entity);
        }

        $channel = $this->session->channel;
        $channel->withoutWorkflows(fn () => $channel->addMessage($question, $this->user));

        return $question;
    }

    /**
     * The message and its files, on no channel yet.
     */
    public function create(): Message
    {
        $isAiAssist = $this->session->isAiAssist();

        $action = new CreateMessageAction(
            new MessageInput(
                app: $this->agent->app,
                company: $this->agent->company,
                user: $this->user,
                type: MessageTypeService::getOrCreate($this->agent->app, AgentMessageTypeEnum::CHAT->value),
                message: AiChatMessagePayload::from([
                    'content' => $this->message,
                    'from_me' => $isAiAssist,
                    'from_ia' => false,
                    'from_human' => $isAiAssist ? true : null,
                    'client_ref' => $this->clientRef,
                    'session_id' => $this->session->uuid,
                    'agent_id' => (int) $this->agent->getId(),
                    'images' => $this->images,
                ])->toArray(),
                is_public: 1,
            )
        );
        $action->runWorkflow = false;

        $question = $action->execute();
        $this->attachFiles($question);

        return $question;
    }

    private function attachFiles(Message $question): void
    {
        // Use a unique tag per upload — AttachFilesystemAction replaces on tag collision, so
        // a shared "attachment" tag would let later uploads silently overwrite earlier ones.
        $attachedUrls = [];
        foreach ($this->attachments as $filesystem) {
            $tag = $filesystem->name !== '' ? $filesystem->name : 'attachment-' . (string) $filesystem->getId();
            $question->addFile($filesystem, $tag);
            $attachedUrls[(string) $filesystem->url] = true;
        }

        // Client-provided URL media (already hosted on the CDN, not uploaded this turn) isn't in
        // $this->attachments, so it never lands on the message — attach it too so the file shows on
        // the message and feeds the cross-channel file rollup. addFileFromUrl only records the URL
        // reference (no re-download). Reuse the existing Filesystem's real name (set when the file
        // was first uploaded) for the attachment tag so filesystem_entities mirrors the file's
        // actual name instead of the hashed URL basename.
        foreach ([...$this->images, ...$this->documents] as $url) {
            if (isset($attachedUrls[$url])) {
                continue;
            }

            $name = $this->resolveFileName($url);
            $question->addFileFromUrl(
                $url,
                $name !== '' ? $name : Str::fileNameFromUrl($url, 'attachment-' . md5($url)),
                $this->agent->app
            );
        }
    }

    /**
     * The real name of the file behind a URL — the Filesystem row created when it was uploaded
     * carries the original name (e.g. "invoice.pdf") even though the URL is a hash. Empty string
     * when the URL was never uploaded through us (a raw external link).
     */
    private function resolveFileName(string $url): string
    {
        $filesystem = Filesystem::fromApp($this->agent->app)
            ->fromCompany($this->agent->company)
            ->where('url', $url)
            ->first();

        return $filesystem !== null ? (string) $filesystem->name : '';
    }
}
