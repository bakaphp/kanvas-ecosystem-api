<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Models;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Baka\Traits\UuidTrait;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\HumanResources\Meetings\Deliveries\Models\MeetingDelivery;
use Kanvas\HumanResources\Meetings\Enums\MeetingSourceEnum;
use Kanvas\HumanResources\Meetings\Enums\MeetingStatusEnum;
use Kanvas\HumanResources\Meetings\Events\Observers\MeetingStatusObserver;
use Kanvas\HumanResources\Meetings\Events\Support\MeetingBroadcastChannel;
use Kanvas\HumanResources\Meetings\Notes\Enums\MeetingNoteKindEnum;
use Kanvas\HumanResources\Meetings\Notes\Models\MeetingActionItem;
use Kanvas\HumanResources\Meetings\Notes\Models\MeetingInsight;
use Kanvas\HumanResources\Meetings\Notes\Models\MeetingNote;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecording;
use Kanvas\HumanResources\Meetings\Sharing\Enums\MeetingVisibilityEnum;
use Kanvas\HumanResources\Meetings\Sharing\Models\MeetingShare;
use Kanvas\HumanResources\Meetings\Transcripts\Models\MeetingTranscript;
use Kanvas\HumanResources\Meetings\Usage\Models\MeetingUsage;
use Kanvas\Users\Models\Users;

/**
 * @property int $id
 * @property string $uuid
 * @property int $apps_id
 * @property int $companies_id
 * @property int $users_id
 * @property int|null $people_id
 * @property string $title
 * @property MeetingStatusEnum $status
 * @property MeetingVisibilityEnum $visibility
 * @property MeetingSourceEnum $source
 * @property Carbon|null $started_at
 * @property Carbon|null $ended_at
 * @property string|null $template a note template slug; null follows the company's default
 */
#[ObservedBy([MeetingStatusObserver::class])]
class Meeting extends BaseModel
{
    use UuidTrait;

    protected $table = 'meetings';

    /**
     * The column's default, for a row read back without a refresh.
     */
    protected $attributes = [
        'visibility' => MeetingVisibilityEnum::PRIVATE->value,
        'source' => MeetingSourceEnum::EXTENSION->value,
    ];

    protected function casts(): array
    {
        return [
            'status' => MeetingStatusEnum::class,
            'visibility' => MeetingVisibilityEnum::class,
            'source' => MeetingSourceEnum::class,
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'participants_notified_at' => 'datetime',
        ];
    }

    /**
     * The CRM contact the meeting is about. Assigning one labels the meeting; it stays private to its owner.
     */
    public function people(): BelongsTo
    {
        return $this->belongsTo(People::class, 'people_id');
    }

    public function recording(): HasOne
    {
        return $this->hasOne(MeetingRecording::class, 'meetings_id');
    }

    public function transcripts(): HasMany
    {
        return $this->hasMany(MeetingTranscript::class, 'meetings_id')->orderBy('version');
    }

    public function latestTranscript(): HasOne
    {
        return $this->hasOne(MeetingTranscript::class, 'meetings_id')->ofMany('version', 'max');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(MeetingNote::class, 'meetings_id');
    }

    public function insights(): HasOne
    {
        return $this->hasOne(MeetingInsight::class, 'meetings_id');
    }

    public function actionItems(): HasMany
    {
        return $this->hasMany(MeetingActionItem::class, 'meetings_id')->orderBy('position');
    }

    /**
     * The report without the owner's own jottings: what a guest outside the company is given.
     */
    public function enhancedNote(): HasOne
    {
        return $this->hasOne(MeetingNote::class, 'meetings_id')->where('kind', MeetingNoteKindEnum::ENHANCED->value);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(MeetingDelivery::class, 'meetings_id')->orderBy('id');
    }

    public function shares(): HasMany
    {
        return $this->hasMany(MeetingShare::class, 'meetings_id')->orderBy('id');
    }

    /**
     * One row per model run: what the transcript and the notes of this meeting cost.
     */
    public function usage(): HasMany
    {
        return $this->hasMany(MeetingUsage::class, 'meetings_id')->orderBy('id');
    }

    /**
     * Where `meeting.status` is broadcast for this meeting: the name a client subscribes to.
     */
    public function broadcastChannel(): string
    {
        return MeetingBroadcastChannel::forMeeting($this);
    }

    /**
     * Who confirmed that the participants were told about the recording. On the ecosystem
     * connection, so an id and not a foreign key.
     */
    public function participantsNotifiedBy(): BelongsTo
    {
        return $this->belongsTo(Users::class, 'participants_notified_by');
    }

    /**
     * Every write goes through the owner, and so does a read of a meeting nobody was given: sharing
     * opens reads only (`scopeVisibleTo`).
     * The company goes in by id: given the model, an app key with no branch widens it to every company.
     */
    public function scopeFromOwner(
        Builder $query,
        UserInterface $user,
        CompanyInterface $company,
        AppInterface $app
    ): Builder {
        return $query
            ->fromApp($app)
            ->fromCompany($company->getId())
            ->where($this->getTable() . '.users_id', $user->getId());
    }

    /**
     * What the user may read in this company: their own meetings, the ones published to the company
     * and the ones shared with them. Never a way in for a write, which stays on `fromOwner`.
     *
     * The company is matched by id on the meeting and the reader must be one of its members, so an
     * app key or an app owner, who may act in every company, reads no further than anybody else.
     */
    public function scopeVisibleTo(
        Builder $query,
        UserInterface $user,
        CompanyInterface $company,
        AppInterface $app
    ): Builder {
        $query->fromApp($app)->fromCompany($company->getId());
        $owner = $this->qualifyColumn('users_id');

        if (! self::isCompanyMember($user, $company)) {
            return $query->where($owner, $user->getId());
        }

        return $query->where(
            fn (Builder $any) => $any
                ->where($owner, $user->getId())
                ->orWhere($this->qualifyColumn('visibility'), MeetingVisibilityEnum::COMPANY->value)
                ->orWhere(fn (Builder $shared) => $this->whereSharedWith($shared, $user))
        );
    }

    /**
     * Somebody else's meetings the user was chosen for, one by one.
     */
    public function scopeSharedWith(
        Builder $query,
        UserInterface $user,
        CompanyInterface $company,
        AppInterface $app
    ): Builder {
        $query->fromApp($app)->fromCompany($company->getId());

        return self::isCompanyMember($user, $company)
            ? $this->whereSharedWith($query, $user)
            : $query->whereRaw('1 = 0');
    }

    /**
     * The meetings published to the whole company, the user's own included.
     */
    public function scopePublishedToCompany(
        Builder $query,
        UserInterface $user,
        CompanyInterface $company,
        AppInterface $app
    ): Builder {
        return $query
            ->fromApp($app)
            ->fromCompany($company->getId())
            ->where($this->qualifyColumn('visibility'), MeetingVisibilityEnum::COMPANY->value)
            ->unless(
                self::isCompanyMember($user, $company),
                fn (Builder $own) => $own->where($this->qualifyColumn('users_id'), $user->getId())
            );
    }

    /**
     * A share counts for nothing on a private meeting, whatever rows it still has.
     */
    protected function whereSharedWith(Builder $query, UserInterface $user): Builder
    {
        return $query
            ->where($this->qualifyColumn('users_id'), '!=', $user->getId())
            ->where($this->qualifyColumn('visibility'), '!=', MeetingVisibilityEnum::PRIVATE->value)
            ->whereHas(
                'shares',
                fn (Builder $shares) => $shares->where('meeting_shares.users_id', $user->getId())->active()
            );
    }

    protected static function isCompanyMember(UserInterface $user, CompanyInterface $company): bool
    {
        return $user instanceof Users && $user->isMemberOf($company);
    }

    public function isOwnedBy(?UserInterface $user): bool
    {
        return $user !== null && (int) $user->getId() === (int) $this->users_id;
    }

    /**
     * The owner as a reader is told: a name, never the email.
     */
    public function ownerName(): ?string
    {
        $owner = $this->user;

        return Str::trimToNull($owner?->firstname . ' ' . $owner?->lastname)
            ?? Str::trimToNull($owner?->displayname);
    }

    /**
     * Run inside a `meeting` transaction: serializes writers that number or dedupe this meeting's children.
     */
    public function lockForWrite(): self
    {
        return self::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
    }

    public static function getByIdFromOwner(
        mixed $id,
        UserInterface $user,
        CompanyInterface $company,
        AppInterface $app
    ): self {
        return self::query()
            ->whereKey($id)
            ->fromOwner($user, $company, $app)
            ->first() ?? throw new ModelNotFoundException('No meeting found with ID ' . $id);
    }

    public static function getByIdVisibleTo(
        mixed $id,
        UserInterface $user,
        CompanyInterface $company,
        AppInterface $app
    ): self {
        return self::query()
            ->whereKey($id)
            ->visibleTo($user, $company, $app)
            ->first() ?? throw new ModelNotFoundException('No meeting found with ID ' . $id);
    }
}
