<?php

declare(strict_types=1);

namespace Kanvas\Guild\Actions;

use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Models\BaseModel;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Actions\CreateMessageAction as CreateSocialMessageAction;
use Kanvas\Social\Messages\DataTransferObject\AiChatMessagePayload;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use Kanvas\Users\Models\Users;
use Throwable;

abstract class RecordEntityNoteAction
{
    abstract protected function entity(): BaseModel;

    abstract protected function resolveNotesChannel(Users $user): ?Channel;

    /**
     * @param  Users|null  $actingUser  Attribution. Null → AI agent user (agent-authored); pass a human for manager records.
     * @param  bool  $fromIa  AI-authored. Pair null actingUser + true for AI, or a human + false for manager records.
     * @param  bool|null  $isPublic  Visibility. Null defers to the message type's `is_public` (the `system` verb
     *                               is private, so an audit note stays out of the feed); pass a value to override
     *                               it for this one note.
     * @param  string  $messageTypeVerb  Give a note kind its own verb when readers must filter it out of (or find it in) the activity.
     * @param  list<Filesystem>  $files  Files already stored, attached to the note as they are.
     * @param  bool  $runWorkflow  False for a note imported from another system, which must not reach the rules that would send it back there.
     */
    public function execute(
        string $body,
        string $tag = 'note',
        ?Users $actingUser = null,
        bool $fromIa = true,
        ?bool $isPublic = null,
        string $messageTypeVerb = 'system',
        ?string $slug = null,
        array $files = [],
        bool $runWorkflow = true
    ): ?Message {
        try {
            $entity = $this->entity();

            $user = $actingUser ?? $entity->company->getAiAgentUser() ?? $entity->user;
            if ($user === null) {
                return null;
            }

            $channel = $this->resolveNotesChannel($user);
            if ($channel === null) {
                return null;
            }

            $messageType = MessageTypeService::getOrCreate($entity->app, $messageTypeVerb);
            $isPublic ??= (bool) $messageType->is_public;

            $messagePayload = new AiChatMessagePayload(
                content: $body,
                from_me: true,
                from_ia: $fromIa,
                raw_data: $body,
            );

            $messageInput = new MessageInput(
                app: $entity->app,
                company: $entity->company,
                user: $user,
                type: $messageType,
                message: $messagePayload->toArray(),
                is_public: (int) $isPublic,
                slug: $slug,
            );

            $createNote = new CreateSocialMessageAction(
                $messageInput,
                SystemModulesRepository::getByModelName($entity::class, $entity->app),
                $entity->getId(),
            );
            $createNote->runWorkflow = $runWorkflow;
            $note = $createNote->execute();

            foreach ($files as $file) {
                $note->addFile($file, $file->name);
            }

            $channel->addMessage($note);
            $note->addTag($tag);

            return $note;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    public function recordAiControl(string $body, ?Users $actingUser = null, bool $runWorkflow = true): ?Message
    {
        return $this->execute(
            body: $body,
            tag: LeadMessageTypeEnum::AI_CONTROL->value,
            actingUser: $actingUser ?? $this->entity()->user,
            fromIa: false,
            messageTypeVerb: LeadMessageTypeEnum::AI_CONTROL->value,
            runWorkflow: $runWorkflow,
        );
    }

    /**
     * The Sales Assist and admin screens draw this row, and pick its icon, from these words (the
     * mode's value, "Mode set to"): rewording it leaves them with a row they cannot read.
     */
    public function recordAiModeSet(string $mode, ?Users $actingUser = null, bool $runWorkflow = true): ?Message
    {
        return $this->recordAiControl($this->agentName() . ' Mode set to ' . $mode, $actingUser, $runWorkflow);
    }

    /**
     * Read by the same screens as recordAiModeSet(): "Follow-up" picks the icon, "disabled" its off state.
     */
    public function recordAiFollowUp(bool $isOn, ?Users $actingUser = null, bool $runWorkflow = true): ?Message
    {
        return $this->recordAiControl($isOn ? 'Follow-up enabled' : 'Follow-up disabled', $actingUser, $runWorkflow);
    }

    protected function agentName(): string
    {
        return 'Sally';
    }
}
