<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Models;

use Baka\Casts\Json;
use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Baka\Traits\DynamicSearchableTrait;
use Baka\Traits\HasLightHouseCache;
use Baka\Traits\SlugTrait;
use Baka\Traits\UuidTrait;
use Baka\Users\Contracts\UserInterface;
use Dyrynda\Database\Support\CascadeSoftDeletes;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Kanvas\ActionEngine\Tasks\Models\TaskList;
use Kanvas\AdminLinks\Enums\AdminLinkSectionEnum;
use Kanvas\AdminLinks\Traits\HasAdminLink;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Filesystem\Traits\HasFilesystemTrait;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\CodingChatSettingEnum;
use Kanvas\Intelligence\Agents\Contracts\ConversesWithCustomer;
use Kanvas\Intelligence\Agents\Contracts\ConversesWithUser;
use Kanvas\Intelligence\Agents\Enums\AgentPhoneChannelEnum;
use Kanvas\Intelligence\Agents\Enums\AgentProviderEnum;
use Kanvas\Intelligence\Agents\Factories\AgentFactory;
use Kanvas\Intelligence\Agents\Neuron\Contracts\BehavesAsKanvasAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\System\SetMyEmailSignatureTool;
use Kanvas\Intelligence\Agents\Observers\AgentObserver;
use Kanvas\Intelligence\Agents\Types\OpenClawAgentHandler;
use Kanvas\Intelligence\Models\BaseModel;
use Kanvas\NervousSystem\Capability\Models\Tool;
use Kanvas\NervousSystem\Scheduling\Models\ScheduledAction;
use Kanvas\Templates\Support\TemplateSandbox;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Traits\CanUseWorkflow;
use NeuronAI\Agent\Agent as NeuronAgent;
use Nevadskiy\Tree\AsTree;
use Override;

/**
 * @property int $id
 * @property string $uuid
 * @property int $apps_id
 * @property int $companies_id
 * @property int $agent_type_id
 * @property int|null $parent_id
 * @property string|null $path
 * @property int $user_id
 * @property int|null $created_by_users_id
 * @property string $name
 * @property string|null $public_name the name customers and users hear; empty means `name`
 * @property string $slug
 * @property string|null $description
 * @property array|null $config
 * @property int|null $company_task_list_id
 * @property array|null $role
 * @property string|null $soul
 * @property string|null $instructions
 * @property string|null $tool_usage
 * @property string|null $output_format
 * @property array|null $identity
 * @property string|null $user_context
 * @property string|null $tools_config
 * @property array|null $voice_config
 * @property array|null $sms_config
 * @property array|null $whatsapp_config
 * @property array|null $reach_out_config
 * @property string|null $deployment_status
 * @property int|null $agent_model_id
 * @property int|null $agent_llm_config_id
 * @property int|null $own_machine_id set only by kanvas:coding:machine-owner; it opens a shell on that machine
 * @property bool $is_active
 * @property bool $is_deleted
 */
#[ObservedBy(AgentObserver::class)]
class Agent extends BaseModel
{
    use HasAdminLink;
    use AsTree;
    use CanUseWorkflow;
    use CascadeSoftDeletes;
    use SlugTrait;
    use UuidTrait;
    use HasFilesystemTrait;
    use DynamicSearchableTrait {
        search as public traitSearch;
    }
    use HasLightHouseCache;

    /** What an agent is TOLD, as opposed to what it can touch. Edits here are snapshotted first. */
    public const array PROMPT_FIELDS = [
        'soul',
        'instructions',
        'identity',
        'user_context',
        'output_format',
        'role',
    ];

    // Set before saving; AgentObserver reads them. Plain properties, so Eloquent never persists them.
    public ?string $versionChangeReason = null;
    public ?int $versionEditedByUserId = null;
    public ?AgentVersion $lastRecordedVersion = null;

    protected $cascadeDeletes = [
        'deployments',
        'swarmMemberships',
        'scheduledActions',
    ];

    protected $fillable = [
        'uuid',
        'apps_id',
        'companies_id',
        'agent_type_id',
        'parent_id',
        'path',
        'user_id',
        'created_by_users_id',
        'name',
        'public_name',
        'slug',
        'description',
        'config',
        'company_task_list_id',
        'role',
        'soul',
        'instructions',
        'tool_usage',
        'output_format',
        'identity',
        'user_context',
        'tools_config',
        'voice_config',
        'sms_config',
        'whatsapp_config',
        'reach_out_config',
        'deployment_status',
        'agent_model_id',
        'agent_llm_config_id',
        'is_active',
        'is_sub_agent',
        'awake_state',
        'last_state_changed_at',
    ];

    #[Override]
    public function getGraphTypeName(): string
    {
        return 'AgentAi';
    }

    #[Override]
    public function adminLinkSection(): AdminLinkSectionEnum
    {
        return AdminLinkSectionEnum::AGENT;
    }

    #[Override]
    public function getRelations(?string $modelClass = null): array
    {
        return func_num_args() > 0 ? [] : $this->relations;
    }

    #[Override]
    public function casts(): array
    {
        return [
            'config' => Json::class,
            'role' => Json::class,
            'identity' => Json::class,
            'voice_config' => Json::class,
            'sms_config' => Json::class,
            'whatsapp_config' => Json::class,
            'reach_out_config' => Json::class,
            'is_active' => 'boolean',
            'is_sub_agent' => 'boolean',
            'own_machine_id' => 'integer',
            'last_state_changed_at' => 'datetime',
        ];
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(AgentType::class, 'agent_type_id');
    }

    /**
     * @param class-string $handler
     */
    public function scopeOfHandler(Builder $query, string $handler): Builder
    {
        return $query->whereHas(
            'type',
            fn (Builder $type): Builder => $type->where('handler', $handler)
        );
    }

    public function model(): BelongsTo
    {
        return $this->belongsTo(AgentModel::class, 'agent_model_id');
    }

    public function llmConfig(): BelongsTo
    {
        return $this->belongsTo(AgentLlmConfig::class, 'agent_llm_config_id');
    }

    public function companyTaskList(): BelongsTo
    {
        return $this->belongsTo(TaskList::class, 'company_task_list_id');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(AgentHistory::class);
    }

    public function communicationChannels(): BelongsToMany
    {
        return $this->belongsToMany(CommunicationChannel::class, 'agent_communication_channels')
            ->withPivot('entry_point', 'config')
            ->withTimestamps();
    }

    public function versions(): HasMany
    {
        return $this->hasMany(AgentVersion::class);
    }

    public function performanceMetrics(): HasMany
    {
        return $this->hasMany(AgentPerformanceMetric::class);
    }

    public function swarms(): BelongsToMany
    {
        return $this->belongsToMany(
            AgentSwarm::class,
            'agent_swarm_members',
            'agent_id',
            'agent_swarm_id'
        )->wherePivot('is_deleted', 0)
         ->withPivot('role', 'config')
         ->withTimestamps();
    }

    public function swarmMemberships(): HasMany
    {
        return $this->hasMany(AgentSwarmMember::class, 'agent_id');
    }

    public function selectedTools(): BelongsToMany
    {
        return $this->belongsToMany(
            Tool::class,
            'nervous_system_agent_selected_tools',
            'agent_id',
            'tool_id'
        );
    }

    public function kanvasModules(): HasMany
    {
        return $this->hasMany(AgentKanvasModule::class, 'agent_id', 'id')
            ->where('agents_kanvas_modules.is_deleted', 0);
    }

    public function activeKanvasModules(): HasMany
    {
        return $this->hasMany(AgentKanvasModule::class, 'agent_id', 'id')
            ->where('agents_kanvas_modules.is_deleted', 0)
            ->where('agents_kanvas_modules.is_active', 1);
    }

    public function dailyCycles(): HasMany
    {
        return $this->hasMany(AgentDailyCycle::class, 'agent_id', 'id')
            ->where('agent_daily_cycles.is_deleted', 0)
            ->orderBy('cycle_date', 'desc');
    }

    public function scheduledActions(): HasMany
    {
        return $this->hasMany(ScheduledAction::class, 'agent_id', 'id')
            ->where('nervous_system_scheduled_actions.is_deleted', 0);
    }

    public function latestDailyCycle(): HasOne
    {
        return $this->hasOne(AgentDailyCycle::class, 'agent_id', 'id')
            ->where('agent_daily_cycles.is_deleted', 0)
            ->latestOfMany('cycle_date');
    }

    public static function getModel(): Model
    {
        return new Agent();
    }

    /**
     * Find an agent by ID scoped to the given company/app.
     * Falls back to a global agent (companies_id = 0) or app-global (apps_id = 0) if not found.
     */
    public static function getByIdWithGlobalFallback(int $id, Apps $app, mixed $company): self
    {
        $companyId = is_int($company) ? $company : $company->getId();

        $agent = self::where('id', $id)
            ->notDeleted()
            ->where(function ($q) use ($app, $companyId) {
                $q->where(function ($q) use ($app, $companyId) {
                    $q->where('apps_id', $app->getId())
                        ->where('companies_id', $companyId);
                })->orWhere(function ($q) use ($app) {
                    $q->where('apps_id', $app->getId())
                        ->where('companies_id', 0);
                })->orWhere(function ($q) use ($companyId) {
                    $q->where('apps_id', 0)
                        ->where('companies_id', $companyId);
                })->orWhere(function ($q) {
                    $q->where('apps_id', 0)
                        ->where('companies_id', 0);
                });
            })
            ->orderByRaw('(apps_id = 0) ASC, (companies_id = 0) ASC')
            ->first();

        if (! $agent) {
            throw new ModelNotFoundException(
                sprintf('No Agent record found with ID %s for this app/company or globally', $id)
            );
        }

        return $agent;
    }

    #[Override]
    protected static function newFactory()
    {
        return new AgentFactory();
    }

    #[Override]
    public function user(): BelongsTo
    {
        return $this->belongsTo(
            Users::class,
            'user_id',
            'id'
        );
    }

    /**
     * The name a customer knows the agent by: its user's first name, which is the name it introduces
     * itself with (HasCustomerPersona), else the agent's own name.
     */
    public function firstName(): ?string
    {
        return Str::trimToNull($this->user?->firstname) ?? Str::trimToNull($this->name);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(
            Users::class,
            'created_by_users_id',
            'id'
        );
    }

    public function deployments(): HasMany
    {
        return $this->hasMany(AgentDeployment::class);
    }

    public function activeDeployment(): HasOne
    {
        return $this->hasOne(AgentDeployment::class)
            ->where('status', 'running')
            ->where('is_deleted', 0)
            ->latestOfMany();
    }

    public function phoneNumber(AgentPhoneChannelEnum $channel): ?string
    {
        return Str::trimToNull((string) ($this->{$channel->configColumn()}['phone_number'] ?? ''));
    }

    /**
     * Whether the company lets this voice agent place calls someone requested (request_call):
     * the "Can place requested calls" switch on its voice settings.
     */
    public function placesRequestedCalls(): bool
    {
        return ($this->voice_config['requested_calls'] ?? false) === true;
    }

    public function smsPhoneNumber(): ?string
    {
        return $this->phoneNumber(AgentPhoneChannelEnum::SMS);
    }

    public function whatsappPhoneNumber(): ?string
    {
        return Str::trimToNull((string) ($this->whatsapp_config['phone_number'] ?? ''));
    }

    /**
     * Whether new leads get this agent's first message. The switch is the agent's own
     * (`reach_out_config.new_leads`), never a company setting or a rule: a company where no agent
     * has it on does not reach out.
     */
    public function reachesOutToNewLeads(): bool
    {
        return (bool) ($this->reach_out_config['new_leads'] ?? false);
    }

    /**
     * @return list<string> the lead sources it is limited to; empty reaches every source
     */
    public function reachOutLeadSources(): array
    {
        return array_values((array) ($this->reach_out_config['lead_source_allowlist'] ?? []));
    }

    /**
     * @param list<string>|null $leadSources null keeps the sources it already has
     */
    public function switchReachOut(bool $enabled = true, ?array $leadSources = null): void
    {
        $config = $this->reach_out_config ?? [];
        $config['new_leads'] = $enabled;

        if ($leadSources !== null) {
            $config['lead_source_allowlist'] = array_values($leadSources);
        }

        $this->reach_out_config = $config;
        $this->saveOrFail();
    }

    /**
     * The agent that reaches out to the company's new leads: the oldest when several have it on.
     */
    public static function forNewLeads(AppInterface $app, CompanyInterface $company): ?self
    {
        return self::query()
            ->servingCompany($app, $company)
            ->whereNotNull('reach_out_config')
            ->orderBy('id')
            ->get()
            ->first(fn (self $agent): bool => $agent->reachesOutToNewLeads());
    }

    /**
     * The agents of the company an integration belongs to, oldest first: the order that decides
     * who keeps a number or an address two of them were given. A row written before integrations
     * were app-scoped has no app; the company bounds it.
     */
    public function scopeOfIntegration(Builder $query, IntegrationsCompany $integrationCompany): Builder
    {
        return $query
            ->fromCompany((int) $integrationCompany->companies_id)
            ->when(
                $integrationCompany->apps_id !== null,
                fn (Builder $agents) => $agents->fromApp((int) $integrationCompany->apps_id)
            )
            ->notDeleted()
            ->orderBy('id');
    }

    /**
     * The agent whose WhatsApp number this is, which is who answers what arrives on it.
     */
    public static function owningWhatsAppNumber(IntegrationsCompany $integrationCompany, string $number): ?self
    {
        return self::query()
            ->ofIntegration($integrationCompany)
            ->whereNotNull('whatsapp_config')
            ->get()
            ->first(fn (self $agent): bool => Str::toE164((string) $agent->whatsappPhoneNumber()) === $number);
    }

    /**
     * The SMS numbers a provider carries for the company's agents. A number lives on one provider:
     * the one its agent names in `sms_config.provider`, or, when it names none, the provider that
     * `$claimsUnassigned` (Twilio, the default carrier).
     *
     * @return array<string, self> E.164 number => the agent that owns it
     */
    public static function smsNumbersCarriedBy(
        IntegrationsCompany $integrationCompany,
        string $provider,
        bool $claimsUnassigned = false
    ): array {
        return array_filter(
            self::smsNumberOwners($integrationCompany),
            fn (self $agent): bool => $agent->smsProvider() === null
                ? $claimsUnassigned
                : $agent->smsProvider() === $provider
        );
    }

    /**
     * A provider's own sending number, unless the agent holding it names another provider: a number
     * on two providers would let a send that names it leave through the wrong one.
     */
    public static function smsNumberForProvider(
        IntegrationsCompany $integrationCompany,
        ?string $number,
        string $provider
    ): ?string {
        if ($number === null) {
            return null;
        }

        $carrier = (self::smsNumberOwners($integrationCompany)[$number] ?? null)?->smsProvider();

        return $carrier === null || $carrier === $provider ? $number : null;
    }

    public function smsProvider(): ?string
    {
        return Str::trimToNull((string) ($this->sms_config['provider'] ?? ''));
    }

    /**
     * @return array<string, self> E.164 number => its agent; the oldest agent keeps a number two of
     *                             them were given
     */
    private static function smsNumberOwners(IntegrationsCompany $integrationCompany): array
    {
        $numbers = [];

        $agents = self::query()
            ->ofIntegration($integrationCompany)
            ->whereNotNull('sms_config')
            ->get();

        foreach ($agents as $agent) {
            $number = Str::trimToNull(Str::toE164((string) $agent->smsPhoneNumber()));

            if ($number !== null) {
                $numbers[$number] ??= $agent;
            }
        }

        return $numbers;
    }

    /**
     * The company's own active agents. An agent is never shared between companies (only an agent
     * type is): a `companies_id = 0` row is the template onboarding clones, and works for nobody.
     */
    public function scopeServingCompany(Builder $query, AppInterface $app, CompanyInterface $company): Builder
    {
        return $query
            ->fromApp($app->getId())
            ->fromCompany($company->getId())
            ->where('is_active', 1)
            ->notDeleted();
    }

    /**
     * The company's own agent of that name, never the app's template; the oldest when two share it.
     */
    public function scopeNamedIn(
        Builder $query,
        AppInterface $app,
        CompanyInterface $company,
        string $name
    ): Builder {
        return $query
            ->fromApp($app->getId())
            // By id: given the model, an app key widens this to every company's agents.
            ->fromCompany($company->getId())
            ->where('name', $name)
            ->notDeleted()
            ->orderBy('id');
    }

    public function isContainerRuntime(): bool
    {
        if ($this->activeDeployment instanceof AgentDeployment) {
            return true;
        }

        $provider = AgentProviderEnum::tryFrom(strtolower($this->type?->provider ?? ''));

        if ($provider?->isRuntimeProvider() === true) {
            return true;
        }

        return $this->type?->handler === OpenClawAgentHandler::class;
    }

    /**
     * Can this agent execute Nervous System board work (own a plan, create/move tasks)? Only in-process
     * Neuron agents (BaseKanvasAgent) can — they're the ones the kernel injects the board toolset into.
     * Container agents run remotely (no local tools), and other in-process types (e.g. CRMAgent)
     * assume a Lead/People entity and fatal when handed a Plan/Task. Use this to keep those out of the
     * executor role instead of assigning work they can't do (or that crashes them).
     */
    public function canExecuteBoardWork(): bool
    {
        $handler = $this->type?->handler;

        if (! is_string($handler) || $handler === '') {
            return false;
        }

        // A hosted runtime (Claude Managed Agents) executes our PHP tools through the custom-tool
        // bridge, so it CAN hold the board toolset — the test is capability, not transport. Machine
        // runtimes (Hermes/OpenClaw) stay excluded: they run their own kanban and cannot hold our
        // tools at all.
        if ($this->isHostedRuntime()) {
            return true;
        }

        return ! $this->isContainerRuntime()
            && is_a($handler, BehavesAsKanvasAgent::class, true);
    }

    /**
     * Whether `RespondToMentionJob` answers for this agent. It only runs a Neuron-shaped handler and drops
     * a hosted or container agent without a trace, so the plan listener wakes those itself.
     */
    public function answersMentions(): bool
    {
        $handler = $this->type?->handler;

        return is_string($handler)
            && class_exists($handler)
            && is_a($handler, BehavesAsKanvasAgent::class, true);
    }

    /**
     * Only an in-process Neuron agent can push its reply piece by piece; a runtime or laravel/ai agent
     * hands the kernel a finished answer. Mirrors the kernel's own routing.
     */
    public function streamsReplies(): bool
    {
        return ! $this->isContainerRuntime()
            && ! CodingChatSettingEnum::isEnabledFor($this)
            && is_a((string) $this->type?->handler, NeuronAgent::class, true);
    }

    /**
     * Vendor-hosted runtime — the loop and sandbox live on the vendor's infrastructure, so there is
     * no deployment row to consult; the agent type's provider is the whole answer.
     */
    public function isHostedRuntime(): bool
    {
        return AgentProviderEnum::tryFrom(strtolower($this->type?->provider ?? ''))?->isHosted() === true;
    }

    /**
     * The company an agent's turn belongs to: its own, or — for a global agent, which has none — the company
     * of the person it is talking to. The handler and every conversation record resolve it here, so a turn
     * can never be filed under a different company than the chat it belongs to.
     */
    public function companyFor(Users $user): CompanyInterface
    {
        return $this->company ?? $user->getCurrentCompany();
    }

    /**
     * Whether this agent talks to a user privately — its handler implements
     * ConversesWithUser. An internal system agent whose conversation stays on the
     * user↔agent channel and never posts into a customer-facing lead timeline.
     */
    public function conversesWithUser(): bool
    {
        $handler = $this->type?->handler;

        return $handler !== null
            && $handler !== ''
            && class_exists($handler)
            && is_subclass_of($handler, ConversesWithUser::class);
    }

    /**
     * Sending email and signing it as the person the agent acts for are separate capabilities: an agent
     * signs only once set_my_email_signature is granted to it, so granting plain sending never starts
     * putting someone's name under mail they did not configure.
     */
    public function signsEmailsAsOwner(): bool
    {
        return $this->conversesWithUser()
            && $this->selectedTools()->active()->where('handler', SetMyEmailSignatureTool::class)->exists();
    }

    /**
     * The persona prompt: soul, instructions and output format, each falling back per field to the
     * AgentType so a type acts as the base persona. Empty when neither the agent nor its type says anything.
     */
    /**
     * The one-line description of the agent for a catalog or a tool list: the soul when it has one, else
     * the description, else the name.
     */
    public function summary(): string
    {
        return $this->soul ?? $this->description ?? $this->name;
    }

    /**
     * The name customers and users hear: the public name when one is set, else the agent's name.
     */
    public function spokenName(): string
    {
        $public = trim((string) $this->public_name);

        return $public !== '' ? $public : trim((string) $this->name);
    }

    /**
     * `config` key: the agents whose threads with a contact this agent also reads. Set through the
     * agent mutations' `shared_thread_agent_ids`, never by hand.
     */
    public const string SHARED_THREADS_CONFIG_KEY = 'shared_thread_agent_ids';

    /**
     * The other agents whose threads this agent reads, as stored (ids only, may include deleted
     * agents; AgentThreadService::readableAgentIds() keeps the ones that still count).
     *
     * @return list<int>
     */
    public function sharedThreadAgentIds(): array
    {
        $ids = is_array($this->config) ? ($this->config[self::SHARED_THREADS_CONFIG_KEY] ?? []) : [];

        return is_array($ids)
            ? array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id): bool => $id > 0)))
            : [];
    }

    public function personaPrompt(): string
    {
        $type = $this->type;
        $coalesce = static fn (?string $own, ?string $inherited): ?string => ($own !== null && $own !== '') ? $own : $inherited;

        return implode("\n\n", array_filter([
            $coalesce($this->soul, $type?->soul),
            $coalesce($this->instructions, $type?->instructions),
            $coalesce($this->output_format, $type?->output_format),
        ]));
    }

    /**
     * voice_config switches that widen what a caller can do. Only an admin sets or clears them; the
     * agent mutations keep the stored value for anyone else.
     */
    public const array ADMIN_ONLY_VOICE_FLAGS = ['recognize_staff_by_phone'];

    /**
     * Whether an inbound caller from the phone on a staff member's profile is taken to be that staff
     * member (their tools and permissions). Off unless an admin turns on
     * `voice_config.recognize_staff_by_phone`: caller ID can be faked.
     */
    public function recognizesStaffByPhone(): bool
    {
        return ($this->voice_config['recognize_staff_by_phone'] ?? false) === true;
    }

    /**
     * Whether this agent is customer-facing — its handler implements ConversesWithCustomer.
     * The mirror of conversesWithUser: an external agent speaks to a prospect as a persona and
     * must stay prospect-isolated (no company-wide ledger recall on the customer surface).
     */
    public function conversesWithCustomer(): bool
    {
        $handler = $this->type?->handler;

        return $handler !== null
            && $handler !== ''
            && class_exists($handler)
            && is_subclass_of($handler, ConversesWithCustomer::class);
    }

    /**
     * A role section (background, steps, output) as one prompt string. Tenants store each section
     * either as a single string or as an array of lines, so every prompt builder must accept both.
     */
    public function roleSection(string $key, string $separator = ' '): string
    {
        $section = is_array($this->role) ? ($this->role[$key] ?? null) : null;

        return is_array($section) ? implode($separator, $section) : (string) $section;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function renderRoleSection(string $key, array $context = [], string $separator = ' '): string
    {
        return TemplateSandbox::render(
            $this->roleSection($key, $separator),
            $context
        );
    }

    /**
     * The agent whose identity is this user, within a tenant — how any user-targeted
     * signal (assignment, @mention, ...) asks "is this teammate actually an agent?".
     * Company-scoped, so it never resolves an agent from another tenant.
     */
    public static function fromUser(
        int $userId,
        AppInterface $app,
        CompanyInterface $company
    ): ?self {
        /** @var self|null $agent */
        $agent = self::query()
            ->fromApp($app)
            ->fromCompany($company)
            ->notDeleted()
            ->where('user_id', $userId)
            ->first();

        return $agent;
    }

    /**
     * The agent a mention of this user wakes. Active agents only, and never through the company owner's
     * login: an agent given it would take that person's mentions and answer in their name. For who WROTE
     * a message, use `fromUser()`.
     */
    public static function reachedByMention(
        int $userId,
        AppInterface $app,
        CompanyInterface $company
    ): ?self {
        if ((int) $company->users_id === $userId && $company->getAiAgentUser()?->getId() !== $userId) {
            return null;
        }

        /** @var self|null $agent */
        $agent = self::query()
            ->fromApp($app)
            ->fromCompany($company)
            ->notDeleted()
            ->where('is_active', 1)
            ->where('user_id', $userId)
            ->first();

        return $agent;
    }

    public function searchableAs(): string
    {
        $app = $this->app ?? app(Apps::class);
        $customIndex = $app->get('app_custom_agent_index') ?? null;

        return config('scout.prefix') . ($customIndex ?? 'agents');
    }

    public function toSearchableArray(): array
    {
        return [
            'id' => (string) $this->id,
            'apps_id' => $this->apps_id,
            'companies_id' => $this->companies_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'deployment_status' => $this->deployment_status,
            'is_active' => $this->is_active,
        ];
    }

    #[Override]
    public function shouldBeSearchable(): bool
    {
        return ! $this->isDeleted();
    }

    public function typesenseCollectionSchema(): array
    {
        return [
            'name' => $this->searchableAs(),
            'fields' => [
                ['name' => 'id', 'type' => 'string'],
                ['name' => 'apps_id', 'type' => 'int64'],
                ['name' => 'companies_id', 'type' => 'int64'],
                ['name' => 'name', 'type' => 'string', 'optional' => true],
                ['name' => 'slug', 'type' => 'string', 'optional' => true],
                ['name' => 'description', 'type' => 'string', 'optional' => true],
                ['name' => 'deployment_status', 'type' => 'string', 'optional' => true],
                ['name' => 'is_active', 'type' => 'bool', 'optional' => true],
            ],
        ];
    }

    public static function search($query = '', $callback = null)
    {
        $query = self::traitSearch($query, $callback)->where('apps_id', app(Apps::class)->getId());
        $user = auth()->user();

        $locationCompany = $user instanceof UserInterface ? LocationContext::readableCompany(static::class, $user) : null;

        if ($locationCompany !== null) {
            $query->where('companies_id', $locationCompany->getId());
        } elseif ($user instanceof UserInterface && ! $user->isAppOwner()) {
            $query->where('companies_id', $user->getCurrentCompany()->getId());
        }

        if ($query->model->isTypesense()) {
            $query->options([
                'query_by' => 'name,slug,description',
            ]);
        }

        return $query;
    }
}
