<?php

declare(strict_types=1);

namespace Kanvas\Social\Channels\Models;

use Baka\Casts\Json;
use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Traits\MorphEntityDataTrait;
use Baka\Traits\SlugTrait;
use Baka\Traits\UuidTrait;
use Baka\Users\Contracts\UserInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Inventory\Categories\Traits\HasCategoriesTrait;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Kanvas\Social\Channels\Events\ChannelMessageAttachedEvent;
use Kanvas\Social\Channels\Events\ChannelMessageCreatedEvent;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\Models\BaseModel;
use Kanvas\Social\Tags\Traits\HasTagsTrait;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Traits\CanUseWorkflow;

/**
 *  class Channels.
 *  @package Kanvas\Social\Channels\Models
 *  @property int $id
 *  @property string $name
 *  @property string $slug
 *  @property string|null $title
 *  @property string|null $description
 *  @property int|null $last_message_id
 *  @property int $apps_id
 *  @property int $companies_id
 *  @property int|null $entity_id
 *  @property string|null $entity_namespace
 *  @property array|null $metadata
 *  @property bool $is_public
 */
class Channel extends BaseModel
{
    use UuidTrait;
    use CanUseWorkflow;
    use HasTagsTrait;
    use HasCategoriesTrait;
    use MorphEntityDataTrait;
    use SlugTrait;

    protected $table = 'channels';

    protected $fillable = [
        'name',
        'slug',
        'description',
        'apps_id',
        'companies_id',
        'entity_id',
        'entity_namespace',
        'users_id',
        'last_message_id',
        'metadata',
        'uuid',
    ];

    protected $casts = [
        'metadata' => Json::class,
    ];

    /**
     * Hidden channels keep their history; clients leave them out of the places a message is sent
     * from. A row built in memory has not read the column's default yet, and it is visible.
     */
    protected function isPublic(): Attribute
    {
        return Attribute::get(fn (mixed $value): bool => $value === null || (bool) $value);
    }

    public function users(): BelongsToMany
    {
        $databaseSocial = config('database.connections.social.database', 'social');

        return $this->belongsToMany(Users::class, $databaseSocial . '.channel_users', 'channel_id', 'users_id')
                ->withTimestamps()
                ->withPivot('roles_id');
    }

    public function systemModule(): BelongsTo
    {
        return $this->belongsTo(SystemModules::class, 'entity_namespace', 'model_name')->where('apps_id', $this->apps_id);
    }

    public function messages(): BelongsToMany
    {
        return $this->belongsToMany(Message::class, 'channel_messages', 'channel_id', 'messages_id')
                ->withTimestamps();
    }

    public function getLastMessage(): ?Message
    {
        return $this->messages()
            ->where('messages.id', $this->last_message_id)
            ->first();
    }

    public function deleteLastMessageLocked(): bool
    {
        $message = $this->getLastMessage();
        if ($message && $message->isLocked()) {
            $newLastMessage = $this->getPreviousMessage($message);
            $this->last_message_id = $newLastMessage?->id;

            return $message->softDelete();
        }

        return false;
    }

    public function addMessage(
        Message $message,
        ?UserInterface $user = null
    ): void {
        $this->attachAsLastMessage($message, $user);

        $this->fireWorkflow(
            WorkflowEnum::UPDATED->value,
            true,
            [
                'message' => $message,
                'user' => $user,
                'app' => $message->app,
                'company' => $message->company,
                // A plain value for rule conditions: a rule that answers a person starts no run for any other message.
                'from_human' => $message->isFromHuman(),
            ]
        );

        if ($message->isBroadcastable()) {
            ChannelMessageCreatedEvent::dispatch($this, $message);
        }
    }

    /**
     * Posted like addMessage(), but the channel's `updated` rule does not run: for a message somebody
     * is already answering, which that rule would answer a second time.
     */
    public function addMessageWithoutRules(
        Message $message,
        ?UserInterface $user = null
    ): void {
        $this->attachAsLastMessage($message, $user);

        if ($message->isBroadcastable()) {
            ChannelMessageCreatedEvent::dispatch($this, $message);
        }
    }

    private function attachAsLastMessage(Message $message, ?UserInterface $user): void
    {
        $this->attachMessage($message, $user?->getId());

        // Update last_message_id regardless
        $this->last_message_id = $message->id;
        $this->saveOrFail();

        ChannelMessageAttachedEvent::dispatch($this, $message);
    }

    /**
     * On the channel without being posted to it: no rule runs, nothing is announced and the last
     * message stays. A message written somewhere else is filed on a second channel this way.
     *
     * @return bool false when the message was on the channel already
     */
    public function attachMessage(
        Message $message,
        ?int $usersId = null,
        ?DateTimeInterface $attachedAt = null
    ): bool {
        if ($this->messages()->where('messages.id', $message->getId())->exists()) {
            return false;
        }

        $this->messages()->attach($message->getId(), [
            'users_id' => $usersId ?? $message->users_id,
            ...($attachedAt !== null ? ['created_at' => $attachedAt, 'updated_at' => $attachedAt] : []),
        ]);

        return true;
    }

    /**
     * The same message on a second channel, never a new one. It was posted on the channel it was
     * written on, so no rule runs here; whoever has this channel open still sees it arrive.
     *
     * @return bool false when the message was on the channel already
     */
    public function attachFromAnotherChannel(Message $message): bool
    {
        $attached = $this->attachMessage($message, attachedAt: self::attachedAfterTheOriginal());
        $this->advanceLastMessage((int) $message->getId());

        if ($attached && $message->isBroadcastable()) {
            ChannelMessageCreatedEvent::dispatch($this, $message);
        }

        return $attached;
    }

    /**
     * A second after now: Message::channels() lists a message's channels in the order it reached
     * them, and the channel it was written on this same second has to stay the first.
     */
    public static function attachedAfterTheOriginal(): Carbon
    {
        return now()->addSecond();
    }

    /**
     * Compared in the database, not against the value this request loaded: two copies landing
     * together must not leave the older message as the channel's last one.
     */
    public function advanceLastMessage(int $messageId): void
    {
        self::query()
            ->whereKey($this->getId())
            ->where(
                fn (Builder $query) => $query
                    ->whereNull('last_message_id')
                    ->orWhere('last_message_id', '<', $messageId)
            )
            ->update(['last_message_id' => $messageId]);
    }

    /**
     * Get the previous message in this channel before the given message.
     */
    public function getPreviousMessage(Message $currentMessage): ?Message
    {
        // Get the timestamp of the current message
        $currentMessageTimestamp = $currentMessage->created_at;

        // Find the previous message in this channel
        return $this->messages()
            ->wherePivot('channel_id', $this->id)
            ->where(function ($query) use ($currentMessageTimestamp, $currentMessage) {
                // Either find messages created before the current one
                $query->where('messages.created_at', '<', $currentMessageTimestamp)
                    // Or if they have the same timestamp, find ones with a lower ID
                    ->orWhere(function ($q) use ($currentMessageTimestamp, $currentMessage) {
                        $q->where('messages.created_at', '=', $currentMessageTimestamp)
                          ->where('messages.id', '<', $currentMessage->id);
                    });
                $query->where('messages.message_types_id', $currentMessage->message_types_id);
            })
            ->orderBy('messages.created_at', 'desc')
            ->orderBy('messages.id', 'desc')
            ->first();
    }

    public static function getBySlug(string $slug, AppInterface $app, CompanyInterface $company): ?self
    {
        return self::query()
            ->where('slug', $slug)
            ->where('companies_id', $company->getId())
            ->where('apps_id', $app->getId())
            ->notDeleted()
            ->first();
    }

    public function isNoteChannel(): bool
    {
        return $this->name === ChannelNameEnum::NOTES->value;
    }

    public function isAiAssistChannel(): bool
    {
        return $this->name == ChannelNameEnum::AI_ASSIST->value;
    }

    /**
     * Staff asking the assistant about a lead or a person. A rep's own chat with an agent is not one,
     * though its slug starts with `ai-assist-` too.
     */
    public function isRecordAiAssistChannel(): bool
    {
        return $this->isAiAssistChannel()
            && in_array($this->entity_namespace, [Lead::class, People::class], true);
    }

    /**
     * Staff talking among themselves or to the agent about the record. Never a customer delivery, so
     * readers label it and writers keep it off the lead and people conversation channels.
     */
    public function isInternalChannel(): bool
    {
        return $this->isNoteChannel() || $this->isAiAssistChannel() || $this->isBackendNotesChannel();
    }

    public function isDefaultChannel(): bool
    {
        return $this->name === ChannelNameEnum::DEFAULT->value;
    }

    /**
     * A person's default channel holds only what the backend files about them (opt-outs, AI on/off,
     * classification), never the customer's conversation. Only the person's: a lead's default channel
     * reads as it always has.
     */
    protected function isBackendNotesChannel(): bool
    {
        return $this->isDefaultChannel() && $this->entity_namespace === People::class;
    }
}
