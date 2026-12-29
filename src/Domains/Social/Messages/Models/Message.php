<?php

declare(strict_types=1);

namespace Kanvas\Social\Messages\Models;

use Baka\Casts\Json;
use Baka\Support\Str;
use Baka\Traits\DynamicSearchableTrait;
use Baka\Traits\HasLightHouseCache;
use Baka\Traits\SoftDeletesTrait;
use Baka\Traits\UuidTrait;
use Baka\Users\Contracts\UserInterface;
use Carbon\Carbon;
use Dyrynda\Database\Support\CascadeSoftDeletes;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Kanvas\AccessControlList\Traits\HasPermissions;
use Kanvas\ActionEngine\Engagements\Models\Engagement;
use Kanvas\AdminLinks\Enums\AdminLinkSectionEnum;
use Kanvas\AdminLinks\Traits\HasAdminLink;
use Kanvas\Approvals\Traits\HasApprovals;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Filesystem\Traits\HasFilesystemTrait;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Inventory\Categories\Traits\HasCategoriesTrait;
use Kanvas\Social\Channels\Events\ChannelMessageCreatedEvent;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Enums\ChannelCategoryEnum;
use Kanvas\Social\Messages\Enums\MessageSenderTypeEnum;
use Kanvas\Social\Messages\Factories\MessageFactory;
use Kanvas\Social\Messages\Observers\MessageObserver;
use Kanvas\Social\MessagesComments\Models\MessageComment;
use Kanvas\Social\MessagesTypes\Models\MessageType;
use Kanvas\Social\MessagesTypes\Repositories\MessagesTypesRepository;
use Kanvas\Social\Models\BaseModel;
use Kanvas\Social\Tags\Traits\HasTagsTrait;
use Kanvas\Users\Models\UserFullTableName;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Repositories\UsersRepository;
use Kanvas\Workflow\Traits\CanUseWorkflow;
use Nevadskiy\Tree\AsTree;
use Override;

/**
 *  Class Message
 *  @property int $id
 *  @property int $parent_id
 *  @property string $parent_unique_id
 *  @property string $uuid
 *  @property int $apps_id
 *  @property int $companies_id
 *  @property int $users_id
 *  @property int|null $people_id
 *  @property int $message_types_id
 *  @property string|array $message
 *  @property string|null $sender_type
 *  @property string $slug
 *  @property int $reactions_count
 *  @property int $comments_count
 *  @property int $total_liked
 *  @property int $total_disliked
 *  @property int $total_view
 *  @property int $is_public
 *  @property int $is_locked
 *  @property int $is_premium
 *  @property int $total_children
 *  @property int $total_saved
 *  @property int $total_shared
 *  @property string|null ip_address
 *  @property bool $is_un_response
 *  @property int|null $response_message_id
 */
// Company, User and App Relationship is defined in KanvasModelTrait,
#[ObservedBy([MessageObserver::class])]
class Message extends BaseModel
{
    use HasAdminLink;
    use UuidTrait;
    use DynamicSearchableTrait {
        search as public traitSearch;
    }
    use HasFactory;
    use HasTagsTrait;
    use CascadeSoftDeletes;
    use SoftDeletesTrait;
    use HasPermissions;
    use AsTree {
        rebuildSubtreePaths as rebuildDescendantPaths;
    }
    use CanUseWorkflow;
    use HasLightHouseCache;
    use HasFilesystemTrait;
    use HasCategoriesTrait;
    use HasApprovals;

    protected $table = 'messages';

    protected $guarded = [
        'uuid',
    ];

    protected $casts = [
        'message' => Json::class,
        'message_types_id' => 'integer',
        'people_id' => 'integer',
        'is_public' => 'integer',
        'is_deleted' => 'boolean',
        'is_un_response' => 'boolean',
        'response_message_id' => 'integer',
    ];

    #[Override]
    public function getGraphTypeName(): string
    {
        return 'Message';
    }

    /**
     * Messages are gated explicitly by RequestMessageApprovalAction, never by their own lifecycle.
     * This is the highest-write table on the platform and every save would otherwise cost an
     * approval_policies lookup to learn there is no on-create policy.
     */
    protected static function approvalUsesLifecycleTriggers(): bool
    {
        return false;
    }

    #[Override]
    public function adminLinkSection(): AdminLinkSectionEnum
    {
        return AdminLinkSectionEnum::MESSAGE;
    }

    protected $cascadeDeletes = ['comments'];

    public const DELETED_AT = 'is_deleted';

    /**
     * The channel the message was written on first, then the ones it was copied to (a lead's
     * AI Assist message is copied to the person's channel), so channels()->first() is where it was
     * written.
     */
    public function channels(): BelongsToMany
    {
        return $this->belongsToMany(Channel::class, 'channel_messages', 'messages_id', 'channel_id')
            ->orderBy('channel_messages.created_at');
    }

    public function messageType(): BelongsTo
    {
        return $this->belongsTo(MessageType::class, 'message_types_id');
    }

    public function people(): BelongsTo
    {
        return $this->belongsTo(People::class, 'people_id', 'id');
    }

    public function isCommunicationMessage(): bool
    {
        return ChannelCategoryEnum::isCommunicationVerb(
            $this->messageType?->verb
        );
    }

    /**
     * Written by a person on the team, as opposed to the customer or an agent.
     */
    public function isFromHuman(): bool
    {
        return (bool) ($this->message['from_human'] ?? false);
    }

    public function appModuleMessage(): HasOne
    {
        return $this->hasOne(AppModuleMessage::class, 'message_id');
    }

    public function appModuleMessages(): HasMany
    {
        return $this->hasMany(AppModuleMessage::class, 'message_id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(
            Users::class,
            'user_messages',
            'messages_id',
            'users_id'
        );
    }

    /**
     * The tree's rebuild is a range update (`path like '<id>.%'`) that gap-locks the `path` index,
     * and concurrent message inserts land in that gap: two inbound deliveries deadlock (1213) and
     * one loses its chaining. A message nobody has replied to has no range to rewrite, so it is
     * moved by primary key; only a real subtree pays for the range.
     */
    protected function rebuildSubtreePaths(): void
    {
        $hasChildren = static::withoutGlobalScopes()
            ->where($this->getParentKeyName(), $this->getKey())
            ->exists();

        if ($hasChildren) {
            $this->rebuildDescendantPaths();

            return;
        }

        $this->newQuery()
            ->whereKey($this->getKey())
            ->update([$this->getPathColumn() => $this->buildPath()->getValue()]);
    }

    public function childrenByType(string $verb): HasMany
    {
        $messageTypeId = MessagesTypesRepository::getByVerb($verb, $this->app)->getId();

        return $this->hasMany(static::class, $this->getParentKeyName())
        ->where('message_types_id', $messageTypeId)
        ->where('is_public', 1)
        ->where('is_deleted', 0);
    }

    /**
     * For a true/false key of the body. A plain `where('message->key', ...)` fails the whole query when it
     * reaches one of the old plain-text bodies.
     */
    public function scopeWhereBodyFlag(Builder $query, string $key, bool $value): Builder
    {
        $column = $query->getQuery()->getGrammar()->wrap($this->qualifyColumn('message'));

        return $query->whereRaw(
            "IF(JSON_VALID({$column}), JSON_EXTRACT({$column}, ?), NULL) = " . ($value ? 'true' : 'false'),
            ['$."' . $key . '"']
        );
    }

    public function getMessage(): array
    {
        /**
         * why? wtf ?
         * because we have a app running that using incorrect json format so we need to handle it
         * @todo remove this once we are sure all apps are using the correct json format
         */
        $value = $this->getRawOriginal('message');

        if (! is_string($value)) {
            return [];
        }

        // First check if it's already valid JSON
        if (Str::isJson($value)) {
            if (str_starts_with($value, '"') && str_ends_with($value, '"')) {
                //if true means the json most likely is a string like this "{\"description\":\"test\"}"
                $value = substr(stripslashes($value), 1, -1);
            }

            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        }

        return is_array($value) ? $value : [];
    }

    /**
     * Message text regardless of body shape — {content}/{text} object, raw string, or
     * double-encoded JSON. Use this, not getMessage(), which returns [] for non-object bodies.
     */
    public function contentText(): string
    {
        $payload = $this->getMessage();
        foreach (['content', 'text', 'message', 'body'] as $key) {
            $value = $payload[$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        $raw = $this->message;
        if (is_string($raw) && $raw !== '') {
            return $raw;
        }

        $original = $this->getRawOriginal('message');
        if (is_string($original) && $original !== '') {
            $decoded = json_decode($original);

            return is_string($decoded) ? $decoded : $original;
        }

        return '';
    }

    /**
     * Attachment URLs on this message, split by how far they travel: images ride natively on every
     * agent backend; audio/PDF/doc ride natively only on the in-process backends (Neuron, Laravel).
     * Single source of truth for the agent channel responders and the @mention job — each was
     * duplicating this loop.
     *
     * @return array{images: list<string>, documents: list<string>}
     */
    public function attachmentUrls(): array
    {
        $images = [];
        $documents = [];

        foreach ($this->files as $file) {
            $url = (string) $file->url;
            if ($url === '') {
                continue;
            }

            if ($file->mediaType()->isImage()) {
                $images[] = $url;
            } else {
                $documents[] = $url;
            }
        }

        return ['images' => $images, 'documents' => $documents];
    }

    /**
     * The name each attachment was uploaded under, keyed by the url `attachmentUrls()` returns.
     * Storage urls end in an opaque hash, so anything copying a file elsewhere needs this to keep
     * a readable name.
     *
     * @return array<string, string>
     */
    public function fileNamesByUrl(): array
    {
        $names = [];

        foreach ($this->files as $file) {
            $url = (string) $file->url;
            $name = trim((string) $file->name);

            if ($url !== '' && $name !== '') {
                $names[$url] = $name;
            }
        }

        return $names;
    }

    public function addMessage(array $message): void
    {
        $this->message = array_merge($this->getMessage(), $message);
        $this->saveOrFail();
    }

    /**
     * One link per record, however many paths file the same message: an agent's history and the lead
     * summary read these links, and a second one reads as a second message.
     */
    public function addEntity(Model $entity): void
    {
        if (! $this->appModuleMessages()->forEntity($entity)->exists()) {
            $this->appModuleMessage()->create([
                'entity_id' => $entity->getId(),
                'apps_id' => $this->apps_id,
                'message_types_id' => $this->message_types_id,
                'companies_id' => $this->companies_id,
                'system_modules' => get_class($entity),
            ]);

            $this->unsetRelation('appModuleMessage');
            $this->unsetRelation('appModuleMessages');
        }

        $this->attachPersonFromEntity($entity);
    }

    /**
     * A message of a lead's customer conversation is the person's as well: their history and the
     * agent's memory of them are read off the person, across every lead they ever had.
     */
    public function addLeadAndPerson(Lead $lead): void
    {
        $this->addEntity($lead);

        if ($lead->people !== null) {
            $this->addEntity($lead->people);
        }
    }

    /**
     * Only real SMS/email/WhatsApp/voice conversations carry a person. The in-app assistant
     * (ai-chat / ai-control) also writes from_me, so the sender type alone is not enough.
     */
    public static function isCustomerCommunication(mixed $payload, ?string $verb): bool
    {
        return is_array($payload)
            && MessageSenderTypeEnum::fromPayload($payload) !== null
            && ChannelCategoryEnum::isCommunicationVerb($verb);
    }

    public static function peopleIdForEntity(string $entityClass, int $entityId): ?int
    {
        $peopleId = match ($entityClass) {
            People::class => $entityId,
            Lead::class => Lead::query()->where('id', $entityId)->value('people_id'),
            Deal::class => Deal::query()->where('id', $entityId)->value('people_id'),
            default => null,
        };

        return $peopleId !== null ? (int) $peopleId : null;
    }

    /**
     * Most connectors create the message first and attach the lead afterwards, so this is where
     * their people_id lands. Same precedence as the backfill: a People link is the precise answer
     * and overwrites, a Lead/Deal only fills a gap.
     *
     * Saved quietly: a regular save would fire the UPDATED workflow on every inbound message.
     */
    private function attachPersonFromEntity(Model $entity): void
    {
        if ($entity::class !== People::class && $this->people_id !== null) {
            return;
        }

        if ($this->sender_type === null || ! $this->isCommunicationMessage()) {
            return;
        }

        $peopleId = self::peopleIdForEntity($entity::class, (int) $entity->getId());

        if ($peopleId === null || $peopleId === $this->people_id) {
            return;
        }

        $this->people_id = $peopleId;
        $this->saveQuietly();
    }

    /**
     * A message usually links several entities (a Lead and its People, for example), and
     * app_module_message carries no ordering. Pass the class you need instead of trusting
     * whichever row comes back first.
     */
    public function entity(?string $class = null): ?Model
    {
        $link = $class === null
            ? $this->appModuleMessage
            : $this->appModuleMessages->first(fn (AppModuleMessage $link) => $link->hasEntityOfClass($class));

        return $link?->resolveEntity();
    }

    public function preferredEntity(string ...$classes): ?Model
    {
        foreach ($classes as $class) {
            $entity = $this->entity($class);

            if ($entity !== null) {
                return $entity;
            }
        }

        return $this->entity();
    }

    /**
     * A link whose entity was since soft-deleted (a merged People, for example) is skipped rather
     * than failing the whole read.
     *
     * @return Collection<int, Model>
     */
    public function entities(): Collection
    {
        return $this->appModuleMessages
            ->map(function (AppModuleMessage $link): ?Model {
                try {
                    return $link->resolveEntity();
                } catch (ModelNotFoundException) {
                    return null;
                }
            })
            ->filter()
            ->values();
    }

    public function engagement(): HasOne
    {
        return $this->hasOne(
            Engagement::class,
            'message_id',
            'id'
        );
    }

    public function getEngagement(): Engagement
    {
        return $this->engagement()->firstOrFail();
    }

    #[Override]
    public function user(): BelongsTo
    {
        return $this->belongsTo(
            UserFullTableName::class,
            'users_id',
            'id'
        );
    }

    public function comments(): HasMany
    {
        return $this->hasMany(MessageComment::class, 'message_id');
    }

    public function getMyInteraction(?UserInterface $user = null): array
    {
        $user = $user ?? auth()->user();
        $userMessage = UserMessage::where('users_id', $user->id)
            ->where('messages_id', $this->id)
            ->first();

        return [
            'is_liked' => (int) ($userMessage?->is_liked),
            'is_disliked' => (int) ($userMessage?->is_disliked),
            'is_saved' => (int) ($userMessage?->is_saved),
            'is_shared' => (int) ($userMessage?->is_shared),
            'is_reported' => (int) ($userMessage?->is_reported),
            'is_purchased' => (int) ($userMessage?->is_purchased),
        ];
    }

    public function searchableAs(): string
    {
        //$message = ! $this->searchableDeleteRecord() ? $this : $this->withTrashed()->find($this->id);
        $message = ! $this->searchableDeleteRecord() ? $this : $this->find($this->id);
        $app = $message->app ?? null;

        /**
         * @todo move this to a global behavior
         * in normal search , id is not set, so we need to use global app
         * [null,{"is_deleted":"1970-01-01T00:00:00.000000Z","app":null}] where null is the id record
         */
        if (! isset($this->id)) {
            $app = app(Apps::class);
        }

        $customIndex = $app ? $app->get('app_custom_message_index') : null;

        return config('scout.prefix') . ($customIndex ?? 'message_index');
    }

    #[Override]
    public function shouldBeSearchable(): bool
    {
        // No foreign key on apps_id: a message can outlive its app, and a re-index asks every one of them.
        if ($this->app === null || $this->isDeleted() || ! $this->isPublic()) {
            return false;
        }

        if ($this->app->get('message_disable_searchable')) {
            return false;
        }

        return ! $this->app->get('index_message_by_type') || $this->isIndexedMessageType();
    }

    /**
     * `message_types_id` carries no foreign key, so the relation can resolve to null — and the
     * observers calling this run inside the write, where a fatal takes the whole save down.
     */
    public function isIndexedMessageType(): bool
    {
        $filterByMessageType = $this->app?->get('index_message_by_type');

        return (bool) $filterByMessageType && $this->messageType?->verb === $filterByMessageType;
    }

    public function isPublic(): bool
    {
        return (bool) $this->is_public;
    }

    public function setPublic(): void
    {
        $this->is_public = 1;
        $this->saveOrFail();
    }

    public function setPrivate(): void
    {
        $this->is_public = 0;
        $this->saveOrFail();
    }

    protected static function newFactory(): Factory
    {
        return MessageFactory::new();
    }

    public function scopeWhereIsPublic(Builder $query): Builder
    {
        return $query->where('is_public', 1);
    }

    public function scopeWhereIsNotPublic(Builder $query): Builder
    {
        return $query->where('is_public', 0);
    }

    public function scopeNotLocked(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('is_locked'), 0);
    }

    /**
     * Scope to control cross-company message visibility.
     *
     * By default messages are public across all companies within the app (current behavior).
     * Set app setting 'restrict_messages_by_company' to true to filter messages
     * by the current user's company (company-scoped feed behavior).
     */
    public function scopeCompanyVisibility(Builder $query): Builder
    {
        if (app()->bound(AppKey::class) && ! app()->bound(CompaniesBranches::class)) {
            return $query;
        }

        $app = app(Apps::class);

        if ($app->get('restrict_messages_by_company')) {
            $company = LocationContext::shoppingCompany(auth()->user());

            return $query->where($this->getTable() . '.companies_id', $company->getId());
        }

        return $query;
    }

    /**
     * A message belongs to the person who wrote it: `myMessages` uses this so a coworker in the
     * same company can never read it by widening a `where`. Fails closed when no user is
     * authenticated, so no caller can turn a missing user into an app-wide list.
     *
     * Overrides the shared `KanvasUsersScopesTrait::scopeFromUser`, which ignores its argument and
     * throws with no user; `UserManagementMutation` relies on it ignoring the argument, so it is not
     * changed there (same reason `ScheduledAction` keeps its own).
     */
    public function scopeFromUser(Builder $query, mixed $user = null): Builder
    {
        $userId = $user instanceof Users ? $user->getId() : auth()->id();

        return $userId !== null
            ? $query->where($this->getTable() . '.users_id', (int) $userId)
            : $query->whereRaw('1 = 0');
    }

    /**
     * What this user may open by id: public messages of the app, their own, their company's, and the
     * ones on a channel they are a member of.
     */
    public function scopeVisibleTo(Builder $query, Users $user, Apps $app): Builder
    {
        return $query
            ->fromApp($app)
            ->when(
                ! $user->isAppOwner(),
                fn (Builder $query) => $query->where(
                    fn (Builder $query) => $query
                        ->where($this->qualifyColumn('is_public'), 1)
                        ->orWhere($this->qualifyColumn('users_id'), $user->getId())
                        ->orWhere($this->qualifyColumn('companies_id'), $user->currentCompanyId())
                        ->orWhereHas(
                            'channels',
                            fn (Builder $channel) => $channel->whereIn(
                                'channels.id',
                                fn (QueryBuilder $members) => $members
                                    ->select('channel_id')
                                    ->from('channel_users')
                                    ->where('users_id', $user->getId())
                            )
                        )
                )
            );
    }

    public static function getVisibleById(int $id, Users $user, Apps $app): self
    {
        $message = self::query()
            ->visibleTo($user, $app)
            ->notDeleted()
            ->find($id);

        return $message ?? throw new ModelNotFoundException('Message not found');
    }

    public function setLock(): void
    {
        $this->is_locked = 1;
        $this->saveOrFail();
    }

    public function setUnlock(): void
    {
        $this->is_locked = 0;
        $this->saveOrFail();
    }

    public function setPremium(): void
    {
        $this->is_premium = 1;
        $this->saveOrFail();
    }

    public function isPremium(): bool
    {
        return (bool) $this->is_premium;
    }

    public function setNotPremium(): void
    {
        $this->is_premium = 0;
        $this->saveOrFail();
    }

    public function isLocked(): bool
    {
        return (bool) $this->is_locked;
    }

    public function isBroadcastable(): bool
    {
        return $this->isPublic() && ! $this->isLocked();
    }

    /**
     * For a message that joined its channels while it could not be shown (held, deleted) and now can.
     */
    public function announceOnChannels(): void
    {
        if (! $this->isBroadcastable()) {
            return;
        }

        /** @var Channel $channel */
        foreach ($this->channels as $channel) {
            ChannelMessageCreatedEvent::dispatch($channel, $this);
        }
    }

    public function getUniqueId(): string
    {
        return (string) $this->verb . '-' . (string) $this->visitor_id;
    }

    public static function getUserMessageCountInTimeFrameBuilder(
        int $userId,
        Apps $app,
        int $hours,
        ?int $messageTypesId = null,
        bool $getChildrenCount = false,
        ?array $messageJsonFilters = null
    ): Builder {
        return self::fromApp($app)
            ->where('users_id', $userId)
            ->when($messageTypesId, fn ($query) => $query->where('message_types_id', $messageTypesId))
            ->where('created_at', '>=', Carbon::now()->subHours($hours))
            ->when($getChildrenCount, fn ($query) => $query->whereNotNull('parent_id'), fn ($query) => $query->whereNull('parent_id'))
            ->when($messageJsonFilters, function ($query) use ($messageJsonFilters) {
                foreach ($messageJsonFilters as $jsonPath => $value) {
                    if (is_array($value)) {
                        // For multiple values, use whereIn with JSON path
                        $query->whereIn("message->{$jsonPath}", $value);
                    } else {
                        // For single value, use where with JSON path
                        $query->where("message->{$jsonPath}", $value);
                    }
                }
            })
            ->withTrashed();
    }

    public function toSearchableArray(): array
    {
        $this->loadMissing(['user', 'messageType']);

        $data = [
            'objectID' => $this->uuid,
            ...$this->toArray(),
            'id' => (string) $this->id, // Typesense requires the document id to be a string
            'message' => $this->normalizeMessageForSearch(), // schema declares `message` as object; legacy string/list bodies get rejected otherwise
            'message_text' => $this->contentText(),
            'user' => [
                'id' => $this->users_id,
                'name' => trim(($this->user->firstname ?? '') . ' ' . ($this->user->lastname ?? '')),
                'displayname' => $this->user->displayname,
            ],
            'message_type' => $this->messageType ? [
                'id' => $this->messageType->id,
                'name' => $this->messageType->name,
                'verb' => $this->messageType->verb,
            ] : null,
            'is_public' => (bool) $this->is_public,
            'is_premium' => (bool) $this->is_premium,
            'is_locked' => (bool) $this->is_locked,
            'is_deleted' => (bool) $this->is_deleted,
            // Typesense schema declares these as int64; toArray() emits ISO-8601 strings, so cast to Unix timestamps
            'created_at' => $this->created_at?->getTimestamp(),
            'updated_at' => $this->updated_at?->getTimestamp(),
        ];

        // Add parent reference for child messages
        if ($this->parent_id) {
            $data['parent'] = [
                'id' => $this->parent_id,
                'uuid' => $this->parent?->uuid,
            ];
        }

        // Add children summary for parent messages
        if (! $this->parent_id) {
            $data['children'] = $this->getSearchableChildrenSummary();
            $data['has_children'] = $this->total_children > 0;
        }

        if ($this->isAlgolia()) {
            $data = $this->fitWithinAlgoliaRecordLimit($data);
        }

        return $data;
    }

    /**
     * A message body can be an entire LLM answer, and Algolia rejects the whole batch over one
     * oversized record (Sentry KANVAS-ECOSYSTEM-5TG), so trim instead of losing the batch.
     * Thread previews go first; the body shrinks in stages after that — a shortened body still
     * matches searches, and the full text is read from the DB on display anyway.
     */
    protected function fitWithinAlgoliaRecordLimit(array $message): array
    {
        return $this->trimToAlgoliaLimit($message)
            ->truncateStrings('children', [500, 200])
            ->forget('children')
            // `message` duplicates `message_text`; shrink the object copy first since search
            // matches on the text field.
            ->truncateStrings('message', [2000, 500, 200])
            ->limitString('message_text', 10000, 2000, 500)
            // Whatever is left is a relation toArray() serialized in — never leave the record
            // over budget, the batch it rides in carries other messages.
            ->truncateEverything(500, 200, 100)
            ->get();
    }

    private function getSearchableChildrenSummary(): array
    {
        return $this->children()
            ->where('is_public', 1)
            ->select(['id', 'uuid', 'message', 'created_at', 'users_id'])
            ->with('user:id,firstname,lastname,displayname')
            ->limit(5) // Increased from 3 for better context
            ->get()
            ->map(fn ($child) => [
                'id' => $child->id,
                'uuid' => $child->uuid,
                'message' => $child->normalizeMessageForSearch(),
                'created_at' => $child->created_at->toIso8601String(),
                'user' => [
                    'id' => $child->users_id,
                    'name' => trim(($child->user->firstname ?? '') . ' ' . ($child->user->lastname ?? '')),
                    'displayname' => $child->user->displayname,
                ],
            ])->toArray();
    }

    /**
     * Bodies are inconsistent (plain string, list, or object — see getMessage()) and Typesense
     * rejects the batch on any shape its collection doesn't hold, so match the collection: the
     * declared object, or flat text on collections that auto-typed `message` as a string
     * (Sentry KANVAS-ECOSYSTEM-628). stdClass so an empty body encodes as `{}`, not `[]`.
     */
    private function normalizeMessageForSearch(): object|string
    {
        $message = $this->getMessage();

        if (array_is_list($message)) {
            $text = $this->contentText();
            $message = $text !== '' ? ['content' => $text] : [];
        }

        // Typesense derives the nested types of an `object` from the first document it indexes, so
        // a reply whose envelope is a LIST of records collides with the scalar types a single-record
        // reply established and the import is rejected. Nothing searches it; `message_text` already
        // carries the prose.
        unset($message['response_json']);

        return $this->searchIndexRejectsObjectField('message')
            ? $this->contentText()
            : (object) $message;
    }

    /**
     * The Typesense schema to be created for the Message model.
     * @psalm-suppress MissingTemplateParam
     */
    public function typesenseCollectionSchema(): array
    {
        return [
            'name' => $this->searchableAs(),
            'fields' => [
                [
                    'name' => 'objectID',
                    'type' => 'string',
                ],
                [
                    'name' => 'id',
                    'type' => 'string',
                ],
                [
                    'name' => 'uuid',
                    'type' => 'string',
                ],
                [
                    'name' => 'parent_id',
                    'type' => 'int64',
                    'optional' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'parent_unique_id',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'apps_id',
                    'type' => 'int64',
                ],
                [
                    'name' => 'companies_id',
                    'type' => 'int64',
                    'facet' => true,
                ],
                [
                    'name' => 'users_id',
                    'type' => 'int64',
                    'facet' => true,
                ],
                [
                    'name' => 'message_types_id',
                    'type' => 'int64',
                    'facet' => true,
                ],
                [
                    'name' => 'message',
                    'type' => 'object',
                ],
                [
                    'name' => 'message_text',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'reactions_count',
                    'type' => 'int64',
                    'sort' => true,
                    'optional' => true,
                ],
                [
                    'name' => 'comments_count',
                    'type' => 'int64',
                    'sort' => true,
                    'optional' => true,
                ],
                [
                    'name' => 'total_liked',
                    'type' => 'int64',
                    'sort' => true,
                    'optional' => true,
                ],
                [
                    'name' => 'total_disliked',
                    'type' => 'int64',
                    'sort' => true,
                    'optional' => true,
                ],
                [
                    'name' => 'total_view',
                    'type' => 'int64',
                    'sort' => true,
                    'optional' => true,
                ],
                [
                    'name' => 'total_children',
                    'type' => 'int64',
                    'sort' => true,
                    'optional' => true,
                ],
                [
                    'name' => 'total_saved',
                    'type' => 'int64',
                    'sort' => true,
                    'optional' => true,
                ],
                [
                    'name' => 'total_shared',
                    'type' => 'int64',
                    'sort' => true,
                    'optional' => true,
                ],
                [
                    'name' => 'is_public',
                    'type' => 'bool',
                    'facet' => true,
                ],
                [
                    'name' => 'is_premium',
                    'type' => 'bool',
                    'facet' => true,
                    'optional' => true,
                ],
                [
                    'name' => 'is_locked',
                    'type' => 'bool',
                    'facet' => true,
                    'optional' => true,
                ],
                [
                    'name' => 'ip_address',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'user',
                    'type' => 'object',
                    'optional' => true,
                ],
                [
                    'name' => 'message_type',
                    'type' => 'object',
                    'optional' => true,
                ],
                [
                    'name' => 'topics',
                    'type' => 'object[]',
                    'optional' => true,
                ],
                [
                    'name' => 'channels',
                    'type' => 'object[]',
                    'optional' => true,
                ],
                [
                    'name' => 'files',
                    'type' => 'object[]',
                    'optional' => true,
                ],
                [
                    'name' => 'tags',
                    'type' => 'string[]',
                    'facet' => true,
                    'optional' => true,
                ],
                [
                    'name' => 'entity',
                    'type' => 'object',
                    'optional' => true,
                ],
                [
                    'name' => 'created_at',
                    'type' => 'int64',
                    'sort' => true,
                ],
                [
                    'name' => 'updated_at',
                    'type' => 'int64',
                    'sort' => true,
                    'optional' => true,
                ],
            ],
            'default_sorting_field' => 'created_at',
            'enable_nested_fields' => true,
        ];
    }

    /**
     * Override search to enforce app and company visibility scoping.
     * @search bypasses @paginate scopes, so this is the only place to enforce multi-tenancy during search.
     * Respects the same 'restrict_messages_by_company' app setting as scopeCompanyVisibility.
     */
    public static function search($query = '', $callback = null)
    {
        $app = app(Apps::class);
        $searchQuery = self::traitSearch($query, $callback)->where('apps_id', $app->getId());

        if ($searchQuery->model->isTypesense()) {
            $searchQuery->options([
                'query_by' => 'message_text',
            ]);
        }

        if (app()->bound(AppKey::class) && ! app()->bound(CompaniesBranches::class)) {
            return $searchQuery;
        }

        $user = auth()->user();

        if ($user instanceof UserInterface && $app->get('restrict_messages_by_company')) {
            $searchQuery->where('companies_id', $user->getCurrentCompany()->getId());
        }

        return $searchQuery;
    }

    /**
     * Admin is a role in the whole app, so an admin manages the messages of the companies they belong to.
     */
    protected function isManagedBy(UserInterface $user): bool
    {
        return $user instanceof Users
            && $user->isAdmin()
            && UsersRepository::worksInCompany($user, $this->app, $this->company);
    }
}
