<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Models;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Contracts\EngageableInterface;
use Baka\Support\Str;
use Baka\Traits\DynamicSearchableTrait;
use Baka\Traits\HasLightHouseCache;
use Baka\Traits\UuidTrait;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Kanvas\AdminLinks\Enums\AdminLinkSectionEnum;
use Kanvas\AdminLinks\Traits\HasAdminLink;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Companies\Support\CompanyScope;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Event\Events\Concerns\HasEventResources;
use Kanvas\Event\Events\Contracts\EventResourceInterface;
use Kanvas\Guild\Agents\Models\Agent;
use Kanvas\Guild\Concerns\HasDefaultChannel;
use Kanvas\Guild\Concerns\TracksClosedAt;
use Kanvas\Guild\Concerns\TracksLastActivity;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleAiStateService;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Guild\Leads\Concerns\HasConnectedStatus;
use Kanvas\Guild\Leads\Concerns\HasFirstAnswer;
use Kanvas\Guild\Leads\Concerns\HasPeopleAiState;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Enums\LeadAttemptFormatEnum;
use Kanvas\Guild\Leads\Enums\LeadFilterEnum;
use Kanvas\Guild\Leads\Factories\LeadFactory;
use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Kanvas\Guild\Leads\Services\LeadVariantInterestProjectionService;
use Kanvas\Guild\Leads\Services\LeadWakeContextService;
use Kanvas\Guild\LeadSubSources\Models\LeadSubSource;
use Kanvas\Guild\Models\BaseModel;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Guild\Pipelines\Models\Pipeline;
use Kanvas\Guild\Pipelines\Models\PipelineStage;
use Kanvas\Intelligence\Agents\Contracts\ProvidesAgentContext;
use Kanvas\Intelligence\Agents\Models\Agent as AgentRecord;
use Kanvas\Intelligence\Enums\ConfigurationEnum as EnumsConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\FollowUp\Concerns\HasManualFollowUpPlan;
use Kanvas\Intelligence\FollowUp\Traits\HasFollowUpState;
use Kanvas\Intelligence\Services\LeadConfigurationService;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Ledger\Contracts\ProvidesLedgerWakeContext;
use Kanvas\NervousSystem\Ledger\Models\Event as LedgerEvent;
use Kanvas\NervousSystem\Ledger\Traits\EmitsLedgerEventsForEntity;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Follows\Traits\FollowersTrait;
use Kanvas\Social\Tags\Traits\HasTagsTrait;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Traits\CanUseWorkflow;
use Override;
use Throwable;

/**
 * Class Leads.
 *
 * @property int $id
 * @property string $uuid
 * @property int $users_id
 * @property int $companies_id
 * @property int|null $apps_id
 * @property int $companies_branches_id
 * @property int $leads_receivers_id
 * @property int $leads_owner_id
 * @property int $leads_status_id
 * @property int $leads_sources_id
 * @property int|null $pipeline_id
 * @property int|null $pipeline_stage_id
 * @property int $people_id
 * @property int $organization_id
 * @property int $leads_types_id
 * @property int $status
 * @property string|null $reason_lost
 * @property string $title
 * @property string $firstname
 * @property string $lastname
 * @property string|null $email
 * @property string $phone
 * @property string|null $description
 * @property string $is_duplicate
 * @property string $third_party_sync_status
 * @property int|null $merged_into_leads_id
 * @property bool $is_deleted
 * @property Carbon|null $closed_at
 */
class Lead extends BaseModel implements
    EventResourceInterface,
    ProvidesAgentContext,
    EngageableInterface,
    ProvidesLedgerWakeContext
{
    use HasAdminLink;
    use HasDefaultChannel;
    use UuidTrait;
    use DynamicSearchableTrait {
        search as public traitSearch;
    }
    use HasTagsTrait;
    use FollowersTrait;
    use CanUseWorkflow;
    use HasLightHouseCache;
    use HasEventResources;
    use HasFollowUpState;
    use HasManualFollowUpPlan;
    use EmitsLedgerEventsForEntity;
    use TracksClosedAt;
    use TracksLastActivity;
    use HasConnectedStatus;
    use HasFirstAnswer;
    use HasPeopleAiState;

    /**
     * What a lead's ledger events say about the customer in free text: a hand-off's summary and need,
     * an agent's verdict on the conversation, why something was skipped or closed, a provider's error
     * (which can quote the number). The ledger channels are public, so these stay on the stored row only.
     */
    public const array LEDGER_BROADCAST_HIDDEN_FIELDS = [
        'summary',
        'need',
        'reason',
        'answer',
        'error',
        'instruction',
    ];

    public const string REACH_OUT_APPLIES_MODE = 'reach_out_applies_mode';

    protected $observables = [
        'softDeleting',
        'softDeleted',
    ];
    protected $table = 'leads';
    protected $guarded = [];

    #[Override]
    protected function casts(): array
    {
        return [
            'closed_at' => 'datetime',
        ];
    }

    public function people(): BelongsTo
    {
        return $this->belongsTo(People::class, 'people_id', 'id');
    }

    public function handoffs(): HasMany
    {
        return $this->hasMany(Handoff::class, 'leads_id')->where('is_deleted', 0);
    }

    public function variantInterests(): HasMany
    {
        return $this->hasMany(LeadVariantInterest::class, 'leads_id');
    }

    #[Override]
    public function getGraphTypeName(): string
    {
        return 'Lead';
    }

    #[Override]
    public function getEngagementApp(): AppInterface
    {
        return $this->app;
    }

    #[Override]
    public function getEngagementCompany(): CompanyInterface
    {
        return $this->company;
    }

    #[Override]
    public function getEngagementChannelSlug(): string
    {
        return (string) $this->uuid;
    }

    /**
     * Exactly what PlainData rendered for a Lead before Lead implemented the contract, so every
     * existing lead template keeps reading the same keys.
     */
    #[Override]
    public function toTemplateData(): array
    {
        return array_merge($this->attributesToArray(), $this->getRelations());
    }

    #[Override]
    public function adminLinkSection(): AdminLinkSectionEnum
    {
        return AdminLinkSectionEnum::LEAD;
    }

    public function participants(): HasMany
    {
        return $this->hasMany(LeadParticipant::class, 'leads_id', 'id');
    }

    public function systemModule(): BelongsTo
    {
        return $this->belongsTo(SystemModules::class, 'apps_id', 'apps_id')
                    ->where('model_name', self::class);
    }

    public function scopeFilterSettings(Builder $query, mixed $user = null): Builder
    {
        //super admin can see all leads
        if (app()->bound(AppKey::class)) {
            return $query;
        }

        $app = app(Apps::class);
        $user = $user instanceof UserInterface ? $user : auth()->user();

        if ($app->get(LeadFilterEnum::FITTER_BY_USER->value)) {
            return $query->where('users_id', $user->getId());
        }

        if ($app->get(LeadFilterEnum::FILTER_BY_BRANCH->value)) {
            return $query->where('companies_branches_id', $user->getCurrentBranch()->getId());
        }

        if ($app->get(LeadFilterEnum::FILTER_BY_OWNER_AGENTS->value) && $user->get('ZOHO_USER_OWNER_ID')) {
            try {
                $query->where('leads_receivers_id', '=', LeadReceiver::getByName('Agents Platform', $app)->getId())
                    ->where('leads_owner_id', $user->getId());
            } catch (Throwable $th) {
                //do nothing
            }
        }

        if ($app->get(LeadFilterEnum::FILTER_BY_AGENTS->value)) {
            $company = $user->getCurrentCompany();
            $agent = Agent::fromCompany($company)->where('users_id', $user->getId())->first();

            if (! $agent) {
                return $query->where('users_id', $user->getId());
            }

            return $query->where(function ($query) use ($user, $agent) {
                $query->where('users_id', $user->getId())
                      ->orWhereIn('users_id', function ($query) use ($agent) {
                          $query->select('users_id')
                                ->from('agents')
                                ->where('companies_id', $agent->companies_id)
                                ->where('owner_linked_source_id', $agent->users_linked_source_id)
                                ->where('status_id', 1)
                                ->where('is_deleted', 0);
                      });
            })->where('is_deleted', 0);
        }

        if ($app->get(LeadFilterEnum::FILTER_BY_SPONSOR->value)) {
            $company = $user->getCurrentCompany();
            $agent = Agent::fromCompany($company)->where('users_id', $user->getId())->first();

            if (! $agent) {
                return $query->where('users_id', $user->getId());
            }

            return $query->where(function ($query) use ($user, $agent) {
                $query->where('users_id', $user->getId())
                      ->orWhereIn('users_id', function ($query) use ($agent) {
                          $query->select('users_id')
                                ->from('agents')
                                ->where('companies_id', $agent->companies_id)
                                ->where('owner_id', $agent->member_id)
                                ->where('status_id', 1)
                                ->where('is_deleted', 0);
                      });
            })->where('is_deleted', 0);
        }

        if ($app->get(LeadFilterEnum::FILTER_EXCLUDE_LEAD_TYPE->value) && is_array($app->get(LeadFilterEnum::FILTER_EXCLUDE_LEAD_TYPE->value))) {
            $query->whereNotIn('leads_types_id', $app->get(LeadFilterEnum::FILTER_EXCLUDE_LEAD_TYPE->value));
        }

        return $query;
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(Users::class, 'leads_owner_id', 'id');
    }

    /**
     * Cast id to string for cross-database relationships where entity_id is char(50).
     * Without this, Eloquent sends integer bindings against a char column,
     * which prevents MySQL from using indexes (full table scan on 400k rows).
     */
    public function getStringIdAttribute(): string
    {
        return (string) $this->id;
    }

    public function socialChannels(): HasMany
    {
        return $this->hasMany(Channel::class, 'entity_id', 'string_id')
            ->whereIn(
                'entity_namespace',
                [
                    self::class,
                    SystemModules::getLegacyNamespace(self::class),
                ]
            )
            ->where('is_deleted', 0);
    }

    public function aiSession(): HasMany
    {
        return $this->hasMany(Session::class, 'entity_id', 'string_id')
            ->where('entity_namespace', self::class);
    }

    /**
     * The agent the lead already talks to, when it still exists. Sessions are keyed by agent, so
     * opening the lead's channels with another one would add a second session to each of them.
     */
    public function conversationAgentId(): ?int
    {
        $agentId = $this->aiSession()
            ->withoutAiAssist()
            ->latest('id')
            ->value('agents_id');

        return $agentId !== null && AgentRecord::where('id', $agentId)->notDeleted()->exists()
            ? (int) $agentId
            : null;
    }

    /**
     * lead note channel
     */
    public function notes(): HasOne
    {
        return $this->hasOne(Channel::class, 'entity_id', 'string_id')
            ->where('entity_namespace', self::class)
            ->where('name', ChannelNameEnum::NOTES->value);
    }

    /**
     * lead default system notes channel
     */
    public function systemNotes(): HasOne
    {
        return $this->hasOne(Channel::class, 'entity_id', 'string_id')
            ->where('entity_namespace', self::class)
            ->where('slug', $this->uuid);
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(LeadReceiver::class, 'leads_receivers_id', 'id');
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(LeadStatus::class, 'leads_status_id', 'id');
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class, 'leads_sources_id', 'id');
    }

    public function subSource(): BelongsTo
    {
        return $this->belongsTo(LeadSubSource::class, 'leads_sub_sources_id', 'id');
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(LeadType::class, 'leads_types_id', 'id');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id', 'id');
    }

    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class, 'leads_id', 'id')->notDeleted();
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(Pipeline::class, 'pipeline_id', 'id');
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class, 'pipeline_stage_id', 'id');
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(LeadAttempt::class, 'id', 'leads_id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(LeadAttempt::class, 'leads_id', 'id');
    }

    /**
     * The lead as its provider sent it, when a CRM pull kept it as an attempt on the lead.
     *
     * @return array<string, mixed>|null
     */
    public function originalAdf(): ?array
    {
        return $this->attempts()
            ->where('format', LeadAttemptFormatEnum::ADF->value)
            ->first()
            ?->request;
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(CompaniesBranches::class, 'companies_branches_id');
    }

    /**
     * Open means the named status (`leads_status_id`), which is what the UI and every CRM pull
     * write. Never gate on the integer `status` column: nothing writes it, so it is the default
     * on every row and reads as open for a closed lead.
     */
    public function isOpen(): bool
    {
        return $this->hasOpenLeadStatus();
    }

    public function scopeIsOpen(Builder $query, CompanyInterface|CompanyScope|null $company = null): Builder
    {
        return $this->scopeHasOpenLeadStatus($query, $company);
    }

    public function isOpenLeadStatusId(?int $statusId): bool
    {
        return LeadStatus::isOpenId($statusId, $this->company);
    }

    public function hasOpenLeadStatus(): bool
    {
        return LeadStatus::isOpenFor(
            $this,
            'status',
            'leads_status_id',
            $this->company
        );
    }

    public function scopeHasOpenLeadStatus(Builder $query, CompanyInterface|CompanyScope|null $company = null): Builder
    {
        return self::constrainOpenStatus(
            $query,
            'leads_status_id',
            $company,
            open: true
        );
    }

    public function scopeHasClosedLeadStatus(
        Builder $query,
        CompanyInterface|CompanyScope|null $company = null
    ): Builder {
        return self::constrainOpenStatus(
            $query,
            'leads_status_id',
            $company,
            open: false
        );
    }

    /**
     * "Open" is the status row's `is_open` plus, for now, a per-company setting, so across a scope the
     * predicate is one group per company: a status open at one company may be closed at another.
     */
    public static function constrainOpenStatus(
        Builder $query,
        string $column,
        CompanyInterface|CompanyScope|null $company,
        bool $open
    ): Builder {
        if (! $company instanceof CompanyScope) {
            return LeadStatus::constrainToState(
                $query,
                $column,
                open: $open,
                company: $company
            );
        }

        $tenantColumn = $query->getModel()->getTable() . '.companies_id';
        $companies = $company->companyIds === [(int) $company->ownCompany->getId()]
            ? collect([$company->ownCompany])
            : Companies::query()->whereIn('id', $company->companyIds)->get();

        return $query->where(function (Builder $outer) use ($companies, $tenantColumn, $column, $open): void {
            foreach ($companies as $member) {
                $outer->orWhere(function (Builder $one) use ($member, $tenantColumn, $column, $open): void {
                    $one->where($tenantColumn, $member->getId());

                    LeadStatus::constrainToState(
                        $one,
                        $column,
                        open: $open,
                        company: $member
                    );
                });
            }
        });
    }

    /**
     * The "open" (default), "closed" or "all" switch every lead-listing tool exposes, in one place.
     */
    public function scopeHavingLeadState(
        Builder $query,
        string $state,
        CompanyInterface|CompanyScope|null $company = null
    ): Builder {
        return match ($state) {
            'closed' => $query->hasClosedLeadStatus($company),
            'all' => $query,
            default => $query->hasOpenLeadStatus($company),
        };
    }

    /**
     * `status` is a column as well as a relation, and the column wins on attribute access, so the
     * named status has to be read off the relation explicitly.
     */
    public function statusName(): ?string
    {
        return LeadStatus::resolveFor($this, 'status', 'leads_status_id')?->name;
    }

    /**
     * What an agent dropped on this lead reads first. `status` is the CRM status by name and `state`
     * whether that status counts as open for this company; an agent that only saw the stage reported a
     * lost deal as an active negotiation.
     *
     * @return array<string, mixed>
     */
    public function agentContextBrief(): array
    {
        return array_filter([
            'type' => 'Lead',
            'id' => $this->getId(),
            'title' => $this->title,
            'contact' => $this->people?->getName(),
            'status' => $this->statusName(),
            'state' => $this->hasOpenLeadStatus() ? 'open' : 'closed',
            'stage' => $this->stage?->name,
            'owner' => $this->owner?->fullName(),
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    public function isActive(): bool
    {
        $statusName = strtolower($this->status()->firstOrFail()->name);

        return $statusName !== 'inactive' && Str::contains($statusName, ['active', 'created', 'hot']);
    }

    public function isAiFollowUpEnabled(): bool
    {
        return in_array($this->getAiFollowUpValue(), [true, 1, '1', 'true'], true);
    }

    public function closeSold(): bool
    {
        return LeadStatus::isSoldName($this->status()->firstOrFail()->name);
    }

    public function closeNotSold(): bool
    {
        if ($this->isActive() || $this->closeSold()) {
            return false;
        }

        return true;
    }

    public function close(): void
    {
        //LeadStatus::getByName('close')->id
        $this->leads_status_id = 6; //change by dynamic
        $this->saveOrFail();
    }

    public function open(): void
    {
        $this->leads_status_id = 2; //change by dynamic
        $this->saveOrFail();
    }

    public function setDuplicate(): self
    {
        $duplicate = LeadStatus::where('name', 'Duplicate')->first();

        if ($duplicate) {
            $this->leads_status_id = $duplicate->getId();
        }

        return $this;
    }

    public function isDuplicate(): bool
    {
        return $this->status()->value('name') === 'Duplicate';
    }

    public function duplicate(): void
    {
        $this->setDuplicate()->saveOrFail();
    }

    #[Override]
    protected static function newFactory()
    {
        return new LeadFactory();
    }

    public function addCoBuyerParticipant(People $people): LeadParticipant
    {
        $type = LeadParticipantType::where('name', 'Co-Buyer')
            ->where('is_deleted', 0)
            ->where('companies_id', $this->companies_id)
            ->first();

        // Find existing participant or create new one
        $participant = LeadParticipant::where('leads_id', $this->id)
            ->where('peoples_id', $people->id)
            ->first();

        if (! $participant) {
            $participant = new LeadParticipant();
        }

        // Set participant data
        $participant->leads_id = $this->id;
        $participant->peoples_id = $people->id;
        $participant->participants_types_id = $type ? $type->id : 0;
        $participant->is_deleted = 0;

        $participant->save();

        return $participant;
    }

    public function addParticipant(People $people): LeadParticipant
    {
        // Find existing participant or create new one
        $participant = LeadParticipant::where('leads_id', $this->id)
            ->where('peoples_id', $people->id)
            ->where('is_deleted', 0)
            ->first();

        if (! $participant) {
            $participant = new LeadParticipant();
        }

        $participant->leads_id = $this->id;
        $participant->peoples_id = $people->id;
        $participant->participants_types_id ??= 0;
        $participant->is_deleted = 0;

        $participant->save();

        return $participant;
    }

    public function removeParticipant(People $people): bool
    {
        return LeadParticipant::where('leads_id', $this->id)
            ->where('peoples_id', $people->id)
            ->firstOrFail()->delete();
    }

    public function setOrganization(Organization $organization): void
    {
        $this->organization_id = $organization->id;
        $this->save();
    }

    #[Override]
    public function shouldBeSearchable(): bool
    {
        return ! $this->isDeleted();
    }

    public function toSearchableArray(): array
    {
        $variantInterests = app(LeadVariantInterestProjectionService::class)->build($this);
        $people = $this->people?->toSearchableArray();
        $lead = [
            'objectID' => "Kanvas\Guild\Leads\Models\Lead::{$this->id}",
            'id' => (string) $this->id,
            'uuid' => (string) $this->uuid,
            'email' => Str::trimToNull($this->email) ?? (string) ($people['email'] ?? ''),
            'phone' => Str::trimToNull($this->phone) ?? (string) ($people['phone'] ?? ''),
            'emails' => array_values(array_unique(array_filter([Str::lowerTrim($this->email), ...($people['emails'] ?? [])]))),
            'phones' => array_values(array_unique([...Str::phoneSearchTerms($this->phone), ...($people['phones'] ?? [])])),
            'title' => (string) $this->title,
            'firstname' => (string) $this->firstname,
            'lastname' => (string) $this->lastname,
            'description' => (string) $this->description,
            'reason_lost' => (string) $this->reason_lost,
            'is_duplicate' => (bool) $this->is_duplicate,
            'users_id' => $this->users_id,
            'companies_id' => $this->companies_id,
            'apps_id' => $this->apps_id,
            'companies_branches_id' => $this->companies_branches_id,
            'leads_receivers_id' => $this->leads_receivers_id,
            'leads_owner_id' => $this->leads_owner_id,
            'leads_status_id' => $this->leads_status_id,
            'leads_sources_id' => $this->leads_sources_id,
            'pipeline_id' => $this->pipeline_id,
            'pipeline_stage_id' => $this->pipeline_stage_id,
            'people_id' => $this->people_id,
            'organization_id' => (int) $this->organization_id,
            'leads_types_id' => $this->leads_types_id,
            'status' => $this->status,
            'created_at' => $this->created_at ? $this->created_at->timestamp : null,
            'updated_at' => $this->updated_at ? $this->updated_at->timestamp : null,
            'people' => $people,
            'variant_interests' => $variantInterests['items'],
            'variant_search_text' => $variantInterests['search_text'],
        ];

        return $lead;
    }

    /**
     * The Typesense schema to be created for the Lead model.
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
                    'name' => 'users_id',
                    'type' => 'int64',
                ],
                [
                    'name' => 'companies_id',
                    'type' => 'int64',
                    'facet' => true,
                ],
                [
                    'name' => 'apps_id',
                    'type' => 'int64',
                    'optional' => true,
                ],
                [
                    'name' => 'companies_branches_id',
                    'type' => 'int64',
                    'facet' => true,
                ],
                [
                    'name' => 'leads_receivers_id',
                    'type' => 'int64',
                    'facet' => true,
                ],
                [
                    'name' => 'leads_owner_id',
                    'type' => 'int64',
                    'facet' => true,
                ],
                [
                    'name' => 'leads_status_id',
                    'type' => 'int64',
                    'facet' => true,
                ],
                [
                    'name' => 'leads_sources_id',
                    'type' => 'int64',
                    'facet' => true,
                ],
                [
                    'name' => 'pipeline_id',
                    'type' => 'int64',
                    'optional' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'pipeline_stage_id',
                    'type' => 'int64',
                    'optional' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'people_id',
                    'type' => 'int64',
                    'facet' => true,
                ],
                [
                    'name' => 'organization_id',
                    'type' => 'int64',
                    'facet' => true,
                    'optional' => true,
                ],
                [
                    'name' => 'leads_types_id',
                    'type' => 'int64',
                    'facet' => true,
                ],
                [
                    'name' => 'status',
                    'type' => 'int64',
                    'facet' => true,
                ],
                [
                    'name' => 'title',
                    'type' => 'string',
                    'sort' => true,
                ],
                [
                    'name' => 'firstname',
                    'type' => 'string',
                    'sort' => true,
                ],
                [
                    'name' => 'lastname',
                    'type' => 'string',
                    'sort' => true,
                ],
                [
                    'name' => 'email',
                    'type' => 'string',
                ],
                [
                    'name' => 'phone',
                    'type' => 'string',
                ],
                [
                    'name' => 'emails',
                    'type' => 'string[]',
                    'optional' => true,
                ],
                [
                    'name' => 'phones',
                    'type' => 'string[]',
                    'optional' => true,
                ],
                [
                    'name' => 'description',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'reason_lost',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'is_duplicate',
                    'type' => 'bool',
                    'facet' => true,
                ],
                [
                    'name' => 'owner',
                    'type' => 'object',
                    'optional' => true,
                ],
                [
                    'name' => 'people',
                    'type' => 'object',
                    'optional' => true,
                ],
                [
                    'name' => 'organization',
                    'type' => 'object',
                    'optional' => true,
                ],
                [
                    'name' => 'source',
                    'type' => 'object',
                    'optional' => true,
                ],
                [
                    'name' => 'status_object',
                    'type' => 'object',
                    'optional' => true,
                ],
                [
                    'name' => 'type',
                    'type' => 'object',
                    'optional' => true,
                ],
                [
                    'name' => 'pipeline',
                    'type' => 'object',
                    'optional' => true,
                ],
                [
                    'name' => 'stage',
                    'type' => 'object',
                    'optional' => true,
                ],
                [
                    'name' => 'tags',
                    'type' => 'string[]',
                    'optional' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'created_at',
                    'type' => 'int64',
                    'sort' => true,
                ],
                [
                    'name' => 'updated_at',
                    'type' => 'int64',
                    'optional' => true,
                ],
                [
                    'name' => 'variant_interests',
                    'type' => 'object[]',
                    'optional' => true,
                ],
                [
                    'name' => 'variant_search_text',
                    'type' => 'string',
                    'optional' => true,
                ],
            ],
            'default_sorting_field' => 'created_at',
            'enable_nested_fields' => true,
        ];
    }

    /**
     * Define the searchable index name.
     */
    public function searchableAs(): string
    {
        $app = $this->app ?? app(Apps::class);
        $customIndex = $app->get('app_custom_lead_index') ?? null;

        return config('scout.prefix') . ($customIndex ?? 'leads');
    }

    public function searchQueryBy(): string
    {
        return $this->queryByLiveFields('title,firstname,lastname,email,phones,emails,description');
    }

    protected function makeAllSearchableUsing(Builder $query): Builder
    {
        return $query->with(['people', ...LeadVariantInterestProjectionService::RELATIONS]);
    }

    public function startShowRoom(): void
    {
        $this->set('is_chrono_running', 1);
        $this->set('chrono_start_date', date('c'));
    }

    public static function search($query = '', $callback = null)
    {
        $app = app(Apps::class);
        $user = auth()->user();

        $app->fireWorkflow(
            event: WorkflowEnum::SEARCH->value,
            params: [
                'search_type' => 'lead',
                'search' => trim($query),
            ]
        );

        $query = self::traitSearch(Str::phoneSearchQuery((string) $query), $callback)->where('apps_id', $app->getId());
        $user = auth()->user();

        /*  if ($user instanceof UserInterface && ! auth()->user()->isAppOwner()) {
             $query->where('companies_id', auth()->user()->getCurrentCompany()->getId());
         } */

        $locationCompany = $user instanceof UserInterface ? LocationContext::readableCompany(static::class, $user) : null;

        if ($locationCompany !== null) {
            $query->where('companies_id', $locationCompany->getId());
        } elseif ($user instanceof UserInterface && ! auth()->user()->isAppOwner()) {
            $query->where('companies_id', auth()->user()->getCurrentCompany()->getId());
        }

        if ($query->model->isTypesense()) {
            $query->options([
                'query_by' => $query->model->searchQueryBy(),
            ]);
        }

        return $query;
    }

    /**
     * LEAD_CONTEXT_INFO is the BDC pipeline's array context, but legacy voice captures left a
     * plain string in it, which array_merge() and indexing readers can't take. A string comes
     * back under `voice_context`.
     *
     * @return array<string, mixed>
     */
    public function getAiContextInfo(): array
    {
        $value = $this->get(EnumsConfigurationEnum::LEAD_CONTEXT_INFO->value);

        return match (true) {
            is_array($value) => $value,
            is_string($value) && trim($value) !== '' => ['voice_context' => trim($value)],
            default => [],
        };
    }

    public function getCurrentPipelineStage(): ?PipelineStage
    {
        if ($this->pipeline_stage_id) {
            return PipelineStage::find($this->pipeline_stage_id);
        }

        return null;
    }

    public function getNextPipelineStage(): ?PipelineStage
    {
        $currentStage = $this->getCurrentPipelineStage();
        if ($currentStage) {
            return PipelineStage::where('pipelines_id', $currentStage->pipelines_id)
                ->where('weight', '>', $currentStage->weight)
                ->where('is_deleted', 0)
                ->orderBy('weight', 'asc')
                ->first();
        }

        return null;
    }

    public function moveToNextPipelineStage(): void
    {
        $nextStage = $this->getNextPipelineStage();
        if ($nextStage) {
            $this->pipeline_stage_id = $nextStage->id;
            $this->saveOrFail();
        }
    }

    /**
     * The subject every email of this lead threads under: the first outreach writes it, a cold
     * inbound gives it, replies and follow-ups read it.
     */
    public function emailThreadSubject(): ?string
    {
        $subject = $this->get(ConfigurationEnum::EMAIL_THREAD_SUBJECT->value);

        return is_string($subject) ? Str::trimToNull($subject) : null;
    }

    /**
     * First touch wins: a later email never renames the thread.
     */
    public function anchorEmailThread(?string $subject): void
    {
        $subject = Str::trimToNull($subject);

        if ($subject !== null && $this->emailThreadSubject() === null) {
            $this->set(ConfigurationEnum::EMAIL_THREAD_SUBJECT->value, $subject);
        }
    }

    /**
     * The thread subject as a reply carries it, or null when the lead has no thread yet.
     */
    public function emailThreadReplySubject(): ?string
    {
        $subject = $this->emailThreadSubject();

        if ($subject === null) {
            return null;
        }

        return preg_match('/^\s*re:/i', $subject) === 1 ? $subject : 'Re: ' . $subject;
    }

    public function resolveAiMode(?bool $isWithinWorkingHours = null): ?IntelligenceModeEnum
    {
        if ($state = $this->peopleAiState()) {
            return new PeopleAiStateService()->effectiveMode(
                $state,
                $this->people,
                $this,
                $isWithinWorkingHours
            );
        }

        $storedMode = $this->get(EnumsConfigurationEnum::AI_MODE->value);
        if ((bool) $this->get(ConfigurationEnum::AI_MODE_IS_MANUAL->value)) {
            return IntelligenceModeEnum::tryFrom((string) $storedMode);
        }

        $configurationService = new LeadConfigurationService();
        $resolvedMode = $configurationService->getLeadTypeAiModeDefault($this, $isWithinWorkingHours)
            ?? $storedMode
            ?? $this->company->get($configurationService->getAiModeKey($this));

        return IntelligenceModeEnum::tryFrom((string) $resolvedMode);
    }

    public function isAiMuted(): bool
    {
        $mode = $this->resolveAiMode();

        return $mode?->isOff() ?? false;
    }

    /**
     * Central extension point for apps that interpret AI support mode
     * differently from the default `ai_mode = SUPPORT` convention.
     */
    public function isAiSupport(): bool
    {
        return $this->resolveAiMode() === IntelligenceModeEnum::SUPPORT;
    }

    public function canRunAiAgent(): bool
    {
        return ! $this->isAiMuted();
    }

    /**
     * Something happened that can change how the AI works this lead (`TriggersEnum` says what): the
     * `trigger-ai` workflow event, whose app default rule applies the lead's AI mode.
     *
     * `$reachOutAppliesMode` is for a lead that was also announced with the `created` event: when an
     * agent reaches out to the company's new leads, that reach-out gives the lead its mode right before
     * reading it, so the rule leaves it alone. An import that announces only the trigger keeps the default.
     *
     * Fired even on a lead whose writes were switched off: an import that says its lead is new still
     * means it.
     */
    public function announceAiTrigger(int $triggerType, bool $reachOutAppliesMode = false): void
    {
        $this->withWorkflows(fn () => $this->fireWorkflow(
            WorkflowEnum::TRIGGER_AI->value,
            true,
            [
                'app' => $this->app,
                'company' => $this->company,
                'trigger_type' => $triggerType,
                ...($reachOutAppliesMode ? [self::REACH_OUT_APPLIES_MODE => true] : []),
            ]
        ));
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function ledgerWakeContext(LedgerEvent $event): array
    {
        return LeadWakeContextService::for($this, $event);
    }

    public function isServiceLead(): bool
    {
        return Str::contains(
            strtolower($this->type?->name ?? ''),
            'service'
        );
    }
}
