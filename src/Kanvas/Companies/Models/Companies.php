<?php

declare(strict_types=1);

namespace Kanvas\Companies\Models;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\DateHelper;
use Baka\Traits\AddressTraitRelationship;
use Baka\Traits\DynamicSearchableTrait;
use Baka\Traits\HashTableTrait;
use Baka\Traits\SoftDeletesTrait;
use Baka\Users\Contracts\UserInterface;
use Bavix\Wallet\Interfaces\Customer;
use Bavix\Wallet\Traits\CanPayFloat;
use Carbon\Carbon;
use Dyrynda\Database\Support\CascadeSoftDeletes;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Actions\CompaniesTotalBranchesAction;
use Kanvas\Companies\Actions\RecordCompanySettingChangeAction;
use Kanvas\Companies\Actions\SetUsersCountAction as CompaniesSetUsersCountAction;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Companies\Enums\Defaults;
use Kanvas\Companies\Factories\CompaniesFactory;
use Kanvas\Companies\Observers\CompaniesObserver;
use Kanvas\Companies\Repositories\CompaniesRepository;
use Kanvas\Companies\Support\BusinessHours;
use Kanvas\Currencies\Models\Currencies;
use Kanvas\Enums\AppEnums;
use Kanvas\Enums\AppSettingsEnums;
use Kanvas\Enums\StateEnums;
use Kanvas\Exceptions\ModelNotFoundException as ExceptionsModelNotFoundException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\FilesystemEntities;
use Kanvas\Filesystem\Repositories\FilesystemEntitiesRepository;
use Kanvas\Filesystem\Traits\HasFilesystemTrait;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Inventory\Regions\Models\Regions;
use Kanvas\KanvasModules\Enums\CompanyKanvasModuleStatusEnum;
use Kanvas\KanvasModules\Enums\KanvasModuleEnum;
use Kanvas\KanvasModules\Models\CompanyKanvasModule;
use Kanvas\Locations\Models\Countries;
use Kanvas\Models\BaseModel;
use Kanvas\Social\Tags\Traits\HasTagsTrait;
use Kanvas\Souk\Wallet\Traits\HasWalletsTrait;
use Kanvas\Subscription\Subscriptions\Models\AppsStripeCustomer;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Templates\Contracts\ExposesTemplateData;
use Kanvas\Users\Models\UserCompanyApps;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;
use Kanvas\Users\Models\UsersAssociatedCompanies;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Traits\CanUseWorkflow;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;
use Override;

/**
 * Companies Model.
 *
 * @property int $id
 * @property int $users_id
 * @property int $system_modules_id
 * @property int $currency_id
 * @property string $uuid
 * @property string $name
 * @property string $profile_image
 * @property string $website
 * @property string $address
 * @property string $zipcode
 * @property string $email
 * @property string $language
 * @property string $timezone
 * @property string $phone
 * @property int $has_activities
 * @property string $country_code
 * @property bool $is_active
 */
#[ObservedBy([CompaniesObserver::class])]
class Companies extends BaseModel implements CompanyInterface, Customer, ExposesTemplateData
{
    use HashTableTrait;
    use HasFilesystemTrait;
    use CanUseWorkflow;
    use DynamicSearchableTrait {
        search as public traitSearch;
    }
    use CascadeSoftDeletes;
    use SoftDeletesTrait;
    use AddressTraitRelationship;
    use CanPayFloat;
    use HasWalletsTrait;
    use HasTagsTrait;

    protected $table = 'companies';

    protected $connection = 'ecosystem';

    protected $cascadeDeletes = ['branches'];

    public const DELETED_AT = 'is_deleted';

    protected $guarded = ['files', 'users_id', 'custom_fields'];

    public $cacheFor = 86400; //1 day
    public $cacheTags = ['companies'];
    public $cachePrefix = 'companies_';
    public $cacheDriver = 'redis';
    protected static $flushCacheOnUpdate = true;

    /**
     * Create a new factory instance for the model.
     *
     * @return Factory
     */
    #[Override]
    protected static function newFactory()
    {
        return CompaniesFactory::new();
    }

    protected function isAuditedSetting(string $key): bool
    {
        return in_array($key, config('kanvas.audited_company_settings', []), true);
    }

    protected function auditSettingChange(string $key, mixed $previousValue, mixed $currentValue): void
    {
        new RecordCompanySettingChangeAction(
            company: $this,
            key: $key,
            previousValue: $previousValue,
            currentValue: $currentValue,
            causer: auth()->user()
        )->execute();
    }

    /**
     * CompaniesBranches relationship.
     */
    #[Override]
    public function branches(): HasMany
    {
        return $this->hasMany(CompaniesBranches::class, 'companies_id');
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(CompaniesAddress::class, 'companies_id');
    }

    public function defaultAddress(): HasOne
    {
        return $this->hasOne(
            CompaniesAddress::class,
            'companies_id'
        )->where('is_default', StateEnums::YES->getValue());
    }

    /**
     * Default Branch.
     * @psalm-suppress MixedReturnStatement
     */
    #[Override]
    public function defaultBranch(): HasOne
    {
        return $this->hasOne(
            CompaniesBranches::class,
            'companies_id'
        )->where('is_default', StateEnums::YES->getValue());
    }

    /**
     * CompaniesBranches relationship.
     */
    #[Override]
    public function branch(): HasOne
    {
        return $this->hasOne(CompaniesBranches::class, 'companies_id');
    }

    /**
     * CompaniesGroups relationship.
     */
    #[Override]
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(CompaniesGroups::class, 'companies_associations');
    }

    public function users(): HasManyThrough
    {
        return $this->hasManyThrough(
            Users::class,
            UsersAssociatedApps::class,
            'companies_id',
            'id',
            'id',
            'users_id'
        )->when(app(Apps::class), function ($query, $app) {
            $query->where('users_associated_apps.apps_id', $app->getId());
        });
    }

    public function integrations(): HasMany
    {
        return $this->hasMany(
            IntegrationsCompany::class,
            'companies_id'
        );
    }

    #[Override]
    public function user(): BelongsTo
    {
        return $this->belongsTo(Users::class, 'users_id');
    }

    /**
     * SystemModules relationship.
     */
    public function systemModule(): BelongsTo
    {
        return $this->belongsTo(SystemModules::class, 'system_modules_id');
    }

    public function kanvasModules(): HasMany
    {
        return $this->hasMany(CompanyKanvasModule::class, 'companies_id', 'id');
    }

    /**
     * Excludes platform infrastructure (Workflow engine, Ecosystem, etc).
     * Always-on, not user-configurable, doesn't belong in consumer UI.
     */
    public function consumerKanvasModules(): HasMany
    {
        return $this->hasMany(CompanyKanvasModule::class, 'companies_id', 'id')
            ->where('is_deleted', 0)
            ->whereHas(
                'module',
                fn (Builder $q): Builder => $q->where('is_internal', 0)->where('is_deleted', 0),
            );
    }

    public function hasModule(KanvasModuleEnum $module, Apps $app): bool
    {
        return $this->kanvasModules()
            ->where('apps_id', $app->getId())
            ->where('kanvas_modules_id', $module->value)
            ->where('is_active', 1)
            ->where('is_deleted', 0)
            ->exists();
    }

    public function grantModule(
        KanvasModuleEnum $module,
        Apps $app,
        CompanyKanvasModuleStatusEnum $status = CompanyKanvasModuleStatusEnum::NOT_CONNECTED,
    ): CompanyKanvasModule {
        return CompanyKanvasModule::updateOrCreate(
            [
                'apps_id' => $app->getId(),
                'companies_id' => $this->getId(),
                'kanvas_modules_id' => $module->value,
            ],
            [
                'is_active' => true,
                'is_deleted' => false,
                'status' => $status->value,
            ],
        );
    }

    /**
     * Currencies relationship.
     */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currencies::class, 'currency_id');
    }

    public function searchableAs(): string
    {
        return config('scout.prefix') . '_companies';
    }

    public function regions(): HasMany
    {
        return $this->hasMany(Regions::class, 'companies_id');
    }

    public function defaultRegion(): HasOne
    {
        return $this->hasOne(Regions::class, 'companies_id')->where('is_default', StateEnums::YES->getValue());
    }

    /**
     * Get the default company key for the current app
     * this is use to store in redis the default company id for the current
     * user in session every time they switch between companies on the diff apps.
     */
    public static function cacheKey(): string
    {
        return Defaults::DEFAULT_COMPANY_APP->getValue() . app(Apps::class)->id;
    }

    public static function searchableIndex(): string
    {
        return Defaults::SEARCHABLE_INDEX->getValue();
    }

    #[Override]
    public function shouldBeSearchable(): bool
    {
        return ! $this->isDeleted();
    }

    /**
     * Get the default company key for the current app
     * this is use to store in redis the default company id for the current
     * user in session every time they switch between companies on the diff apps.
     */
    public function branchCacheKey(): string
    {
        return Defaults::DEFAULT_COMPANY_BRANCH_APP->getValue() . app(Apps::class)->id . '_' . $this->getKey();
    }

    public function getTotalUsersAttribute(): int
    {
        return (int) ($this->get('total_users') ?? new CompaniesSetUsersCountAction($this)->execute());
    }

    public function getTotalBranchesAttribute(): int
    {
        return (int) ($this->get('total_branches') ?? new CompaniesTotalBranchesAction($this)->execute());
    }

    #[Override]
    public static function getById(mixed $id, ?AppInterface $app = null): self
    {
        try {
            return self::where('id', $id)
            ->notDeleted()
            ->firstOrFail();
        } catch (ModelNotFoundException $e) {
            //we want to expose the not found msg
            throw new ExceptionsModelNotFoundException($e->getMessage() . " $id");
        }
    }

    /**
     * Associate user to this company.
     * @psalm-suppress MixedReturnStatement
     */
    public function associateUser(
        Users $user,
        int|bool $isActive,
        CompaniesBranches $branch,
        ?int $userRoleId = null,
        ?string $companyUserIdentifier = null
    ): UsersAssociatedCompanies {
        return UsersAssociatedCompanies::firstOrCreate([
            'users_id' => $user->getKey(),
            'companies_id' => $this->getKey(),
            'companies_branches_id' => $branch->id,
        ], [
            'identify_id' => $companyUserIdentifier ?? $user->id,
            'user_active' => (int) $isActive,
            'user_role' => $userRoleId ?? $user->roles_id,
        ]);
    }

    /**
     * Associate user to the app.
     * @psalm-suppress MixedReturnStatement
     */
    public function associateUserApp(
        Users $user,
        Apps $app,
        int $isActive,
        ?int $userRoleId = null,
        ?string $password = null,
        ?string $companyUserIdentifier = null
    ): UsersAssociatedApps {
        return UsersAssociatedApps::firstOrCreate([
            'users_id' => $user->getKey(),
            'companies_id' => $this->getKey(),
            'apps_id' => $app->getKey(),
        ], [
            'identify_id' => $companyUserIdentifier ?? $user->id,
            'user_active' => $isActive,
            'user_role' => $userRoleId ?? $user->roles_id,
            'password' => $password,
            'email' => $user->email,
            'firstname' => $user->firstname,
            'lastname' => $user->lastname,
        ]);
    }

    /**
     * Associate company to the app.
     * @psalm-suppress MixedReturnStatement
     */
    public function associateApp(Apps $app): UserCompanyApps
    {
        return UserCompanyApps::firstOrCreate([
            'apps_id' => $app->getId(),
            'companies_id' => $this->getId(),
        ]);
    }

    /**
     * Is this user the owner of this company?
     */
    public function isOwner(Users $user): bool
    {
        return $this->users_id === $user->getKey();
    }

    public function isActive(): bool
    {
        return (bool) $this->is_active;
    }

    /**
     * Not deleted scope.
     */
    public function scopeUserAssociated(Builder $query): Builder
    {
        $user = Auth::user();
        $app = app(Apps::class);

        return $query->select('companies.*')
            ->join(
                'users_associated_apps',
                'users_associated_apps.companies_id',
                '=',
                'companies.id'
            )->when(! $user->isAdmin(), function ($query) use ($user) {
                $query->where('users_associated_apps.users_id', '=', $user->getKey());
            })
            ->where('users_associated_apps.is_deleted', '=', StateEnums::NO->getValue())
            ->where('users_associated_apps.apps_id', '=', $app->getKey())
            ->where('companies.is_deleted', '=', StateEnums::NO->getValue())
            ->groupBy('companies.id');
    }

    public function scopeCompanyInApp(Builder $query): Builder
    {
        $app = app(Apps::class);

        $user = auth()->user();

        // If user CANNOT view all companies, limit to their companies only
        if (! $user->isAdmin()) {
            return $query->whereIn('companies.id', function ($subquery) use ($app, $user) {
                $subquery->select('companies_id')
                    ->from('users_associated_apps')
                    ->where('apps_id', $app->getId())
                    ->where('is_deleted', StateEnums::NO->getValue())
                    ->where('users_id', $user->getId());
            });
        }

        return $query->whereIn('companies.id', function ($subquery) use ($app) {
            $subquery->select('companies_id')
                ->from('user_company_apps')
                ->where('apps_id', $app->getId());
        });
    }

    public static function search($query = '', $callback = null)
    {
        $query = self::traitSearch($query, $callback)->whereIn('apps', [app(Apps::class)->getId()]);
        if (! auth()->user()->isAdmin()) {
            $query->whereIn('users', [auth()->user()->getId()]);
        }

        if ($query->model->isTypesense()) {
            $query->options([
                'query_by' => 'name,email,address,phone,website',
            ]);
        }

        return $query;
    }

    public function toSearchableArray()
    {
        $array = $this->toArray();
        $array['apps'] = UserCompanyApps::where('companies_id', $this->id)->get()->pluck('apps_id')->toArray();
        $array['users'] = CompaniesRepository::getAllCompanyUsers($this)->pluck('id')->toArray();
        $array = $this->transform($array);
        $array['id'] = (string) $this->getKey();
        $array['created_at'] = $this->created_at?->timestamp ?? 0;
        $array['is_active'] = (bool) $this->is_active;
        $array['is_deleted'] = (bool) $this->is_deleted;
        $array['zipcode'] = (string) ($this->zipcode ?? '');
        $array['phone'] = (string) ($this->phone ?? '');

        return $array;
    }

    public function getPhoto(): ?FilesystemEntities
    {
        $app = app(Apps::class);
        $defaultAvatarId = $app->get(AppSettingsEnums::DEFAULT_COMPANY_AVATAR->getValue());

        return $this->getFileByName('photo') ?: ($defaultAvatarId ? FilesystemEntitiesRepository::getFileFromEntityById($defaultAvatarId) : null);
    }

    public function getStripeAccount(AppInterface $app): AppsStripeCustomer
    {
        return AppsStripeCustomer::firstOrCreate([
            'companies_id' => $this->getId(),
            'apps_id' => $app->getId(),
        ]);
    }

    /**
     * ISO 3166-1 alpha-2, upper case. The column first, then the `country_code` setting, then the
     * countries row; null when none of them says.
     */
    public function countryCode(): ?string
    {
        $code = trim((string) ($this->country_code ?: $this->get(ConfigurationEnum::COUNTRY_CODE->value)));

        if ($code === '' && (int) $this->countries_id > 0) {
            $code = (string) Countries::query()->whereKey((int) $this->countries_id)->value('code');
        }

        $code = strtoupper(trim($code));

        return strlen($code) === 2 ? $code : null;
    }

    public function getAiAgentUser(): ?Users
    {
        $agentUserId = $this->get(IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value);

        return $agentUserId !== null ? Users::getById((int) $agentUserId) : null;
    }

    public function getAiAgentUserOrFail(): Users
    {
        $user = $this->getAiAgentUser();

        if ($user === null) {
            throw new ValidationException(sprintf(
                'No AI agent user configured for company %d (%s). '
                . 'Set %s in the company configuration.',
                $this->getId(),
                $this->name,
                IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value,
            ));
        }

        return $user;
    }

    public function requiresAgentHumanApproval(): bool
    {
        return IntelligenceModeEnum::tryFrom(
            (string) $this->get(IntelligenceConfigurationEnum::AGENT_AI_MODE->value)
        )?->requiresHumanApproval() ?? false;
    }

    /**
     * Roles are app-wide, so being an admin says nothing about which company: only a member of this
     * company or an owner of the app may manage it.
     */
    public function hasCompanyPermission(UserInterface $user, ?AppInterface $app = null): void
    {
        $app ??= app(Apps::class);
        CompaniesRepository::hasAccessToThisApp($this, $app);

        if (! $user instanceof Users || (! $user->isMemberOf($this) && ! $user->isOwnerOf($app))) {
            throw new AuthorizationException(
                'You are not allowed to perform this action for company ' . $this->name
            );
        }
    }

    /**
     * The Typesense schema to be created for the Companies model.
     */
    public function typesenseCollectionSchema(): array
    {
        return [
            'name' => $this->searchableAs(),
            'fields' => [
                [
                    'name' => 'id',
                    'type' => 'string',
                ],
                [
                    'name' => 'users_id',
                    'type' => 'int64',
                ],
                [
                    'name' => 'system_modules_id',
                    'type' => 'int64',
                    'optional' => true,
                ],
                [
                    'name' => 'currency_id',
                    'type' => 'int64',
                    'optional' => true,
                ],
                [
                    'name' => 'uuid',
                    'type' => 'string',
                ],
                [
                    'name' => 'name',
                    'type' => 'string',
                    'sort' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'profile_image',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'website',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'address',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'zipcode',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'email',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'language',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'timezone',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'phone',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'country_code',
                    'type' => 'string',
                    'optional' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'is_active',
                    'type' => 'bool',
                    'facet' => true,
                ],
                [
                    'name' => 'is_deleted',
                    'type' => 'bool',
                ],
                [
                    'name' => 'has_activities',
                    'type' => 'int64',
                    'optional' => true,
                ],
                [
                    'name' => 'apps',
                    'type' => 'int64[]',
                    'facet' => true,
                ],
                [
                    'name' => 'users',
                    'type' => 'int64[]',
                    'facet' => true,
                ],
                [
                    'name' => 'total_users',
                    'type' => 'int64',
                    'optional' => true,
                    'sort' => true,
                ],
                [
                    'name' => 'total_branches',
                    'type' => 'int64',
                    'optional' => true,
                    'sort' => true,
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
            ],
            'default_sorting_field' => 'created_at',
            'enable_nested_fields' => true,
        ];
    }

    /**
     * The `timezone` column is nullable and free-form despite the `@property
     * string` docblock, so it holds both NULL and unusable values. Returns null
     * for either; callers pick their own fallback.
     */
    public function getTimezone(): ?string
    {
        return DateHelper::validTimezone($this->timezone);
    }

    /**
     * For callers whose fallback is UTC. One that falls back to anything else, or reads "not set" off
     * the null, keeps using getTimezone().
     */
    public function getTimezoneOrUtc(): string
    {
        return $this->getTimezone() ?? 'UTC';
    }

    /**
     * A holiday the company closes for is outside working hours, so the AI-mode and first-message
     * gates that call this take the closed-hours setting on it. The company stays open on the
     * holidays it lists in `working_holiday_days`.
     */
    public function isWithinWorkingHours(Carbon $now): bool
    {
        $hours = new BusinessHours($this, (string) AppEnums::DEFAULT_TIMEZONE->getValue());

        if (! $hours->hasSchedule()) {
            throw new InvalidArgumentException('Working days schedule is not set or invalid for company ID: ' . $this->getId());
        }

        return $hours->isOpenAt($now);
    }

    public function isAIEnabled(): bool
    {
        return (bool) $this->get('ai');
    }

    #[Override]
    public function toTemplateData(): array
    {
        return [
            'id' => $this->getId(),
            'uuid' => $this->uuid,
            'name' => $this->name,
            'profile_image' => $this->profile_image,
            'website' => $this->website,
            'email' => $this->email,
            'phone' => $this->phone,
            'address' => $this->address,
            'address_2' => $this->address_2,
            'city' => $this->city,
            'state' => $this->state,
            'zip' => $this->zip,
            'country' => $this->country,
            'timezone' => $this->timezone,
            'language' => $this->language,
        ];
    }
}
