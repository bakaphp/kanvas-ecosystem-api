<?php

declare(strict_types=1);

namespace Kanvas\Users\Models;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Baka\Traits\DynamicSearchableTrait;
use Baka\Traits\HashTableTrait;
use Baka\Traits\KanvasModelTrait;
use Baka\Users\Contracts\UserInterface;
use Bavix\Wallet\Interfaces\Confirmable;
use Bavix\Wallet\Traits\CanConfirm;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\ModelNotFoundException as EloquentModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\AccessControlList\Traits\HasModuleAccess;
use Kanvas\Apps\Enums\DefaultRoles;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\Actions\RegisterUsersAppAction;
use Kanvas\Auth\Contracts\Authenticatable as ContractsAuthenticatable;
use Kanvas\Auth\Exceptions\AuthenticationException;
use Kanvas\Auth\Support\PasswordResetToken;
use Kanvas\Auth\Traits\HasApiTokens;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Enums\AppEnums;
use Kanvas\Enums\AppSettingsEnums;
use Kanvas\Enums\StateEnums;
use Kanvas\Exceptions\InternalServerErrorException;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Exceptions\ModelNotFoundException as ExceptionsModelNotFoundException;
use Kanvas\Filesystem\Models\FilesystemEntities;
use Kanvas\Filesystem\Repositories\FilesystemEntitiesRepository;
use Kanvas\Filesystem\Traits\HasFilesystemTrait;
use Kanvas\Locations\Models\Cities;
use Kanvas\Locations\Models\Countries;
use Kanvas\Locations\Models\States;
use Kanvas\Notifications\Models\Notifications;
use Kanvas\Notifications\Traits\CanBeNotifiedTrait;
use Kanvas\Notifications\Traits\HasNotificationSettings;
use Kanvas\Roles\Models\Roles;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Follows\Traits\FollowersTrait;
use Kanvas\Social\Interactions\Traits\LikableTrait;
use Kanvas\Social\Users\Traits\CanBlockUser;
use Kanvas\Social\UsersRatings\Traits\HasRating;
use Kanvas\Souk\Loyalty\Models\LoyaltyTierMembership;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Wallet\Traits\HasWalletsTrait;
use Kanvas\Subscription\Subscriptions\Models\AppsStripeCustomer;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Templates\Contracts\ExposesTemplateData;
use Kanvas\Users\Enums\UserConfigEnum;
use Kanvas\Users\Factories\UsersFactory;
use Kanvas\Users\Repositories\UsersRepository;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Traits\CanUseWorkflow;
use NotificationChannels\Expo\ExpoPushToken;
use Override;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Silber\Bouncer\Database\HasRolesAndAbilities;
use Throwable;

/**
 * Users Model.
 *
 * @property string $uuid
 * @property string $email
 * @property string $password
 * @property string $firstname
 * @property string $lastname
 * @property string $description
 * @property int    $roles_id
 * @property string $displayname
 * @property int    $default_company
 * @property int    $default_company_branch
 * @property int    $city_id
 * @property int    $state_id
 * @property int    $country_id
 * @property string $registered
 * @property string $lastvisit
 * @property string $sex
 * @property string $dob
 * @property string $timezone
 * @property string $phone_number
 * @property string $cell_phone_number
 * @property int    $profile_privacy
 * @property string $profile_image
 * @property string $profile_header
 * @property string $profile_header_mobile
 * @property int    $user_active
 * @property int    $user_login_tries
 * @property int    $user_last_login_try
 * @property int    $session_time
 * @property int    $session_page
 * @property int    $welcome
 * @property string $user_activation_key
 * @property string $user_activation_email
 * @property ?string $user_activation_forgot
 * @property string $language
 * @property int    $karma
 * @property int    $votes
 * @property int    $votes_points
 * @property int    $banned
 * @property string $location
 * @property int    $system_modules_id
 * @property int    $status
 * @property string $address_1
 * @property string $address_2
 * @property string $zip_code
 * @property int    $user_recover_code
 * @property int    $is_deleted
 * @property string $created_at
 * @property string $updated_at
 */
class Users extends Authenticatable implements UserInterface, ContractsAuthenticatable, Confirmable, ExposesTemplateData
{
    use HashTableTrait;
    use Notifiable;
    use HasFactory;
    use HasApiTokens;
    use HasRolesAndAbilities;
    use HasModuleAccess;
    use LikableTrait;
    use FollowersTrait;
    use HasFilesystemTrait;
    use KanvasModelTrait;
    use HasNotificationSettings;
    use CanBlockUser;
    use CanBeNotifiedTrait;
    use DynamicSearchableTrait {
        search as public traitSearch;
    }
    use HasRating;
    use CanUseWorkflow;
    use HasWalletsTrait;
    use CanConfirm;

    protected ?string $defaultCompanyName = null;
    protected ?string $currentDeviceId = null;

    protected $guarded = [];

    protected $casts = [
        'default_company' => 'integer',
        'default_company_branch' => 'integer',
        'welcome' => 'boolean',
    ];

    protected $hidden = [
        'password',
        'user_activation_key',
        'user_activation_email',
        'user_activation_forgot',
    ];

    protected $fillable = [
        'email',
        'password',
        'firstname',
        'lastname',
        'description',
        'roles_id',
        'displayname',
        'default_company',
        'default_company_branch',
        'city_id',
        'state_id',
        'country_id',
        'registered',
        'lastvisit',
        'sex',
        'dob',
        'timezone',
        'phone_number',
        'cell_phone_number',
        'profile_privacy',
        'profile_image',
        'profile_header',
        'profile_header_mobile',
        'user_active',
        'user_login_tries',
        'user_last_login_try',
        'welcome',
        'user_activation_key',
        'user_activation_email',
        'user_activation_forgot',
        'language',
        'karma',
        'votes',
        'votes_points',
        'banned',
        'location',
        'status',
        'address_1',
        'address_2',
        'zip_code',
        'user_recover_code',
    ];

    protected $connection = 'mysql';

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'users';

    /**
     * Get id.
     */
    #[Override]
    public function getId(): int
    {
        return (int) $this->getKey();
    }

    /**
     * Get uuid.
     */
    #[Override]
    public function getUuid(): string
    {
        return $this->uuid;
    }

    /**
     * overwrite hash table trait primary key
     */
    protected function getSettingsPrimaryKey(): string
    {
        return 'users_id';
    }

    /**
     * Create a new factory instance for the model.
     *
     * @return \Illuminate\Database\Eloquent\Factories\Factory
     */
    protected static function newFactory()
    {
        return UsersFactory::new();
    }

    /**
     * Apps relationship.
     * use distinct() to avoid duplicate apps.
     * @psalm-suppress MixedReturnStatement
     */
    #[Override]
    public function apps(): HasManyThrough
    {
        // return $this->hasMany(Companies::class, 'users_id');
        return $this->hasManyThrough(
            Apps::class,
            UsersAssociatedApps::class,
            'users_id',
            'id',
            'id',
            'apps_id'
        )->where('apps.is_deleted', StateEnums::NO->getValue())->distinct();
    }

    public function systemModule(): BelongsTo
    {
        return $this->belongsTo(SystemModules::class, 'apps_id', 'apps_id')->where('model_name', self::class);
    }

    /**
     * Companies relationship.
     * use distinct() to avoid duplicate companies.
     * @psalm-suppress MixedReturnStatement
     */
    #[Override]
    public function companies(): HasManyThrough
    {
        // return $this->hasMany(Companies::class, 'users_id');
        return $this->hasManyThrough(
            Companies::class,
            UsersAssociatedApps::class,
            'users_id',
            'id',
            'id',
            'companies_id'
        )->where('users_associated_apps.apps_id', app(Apps::class)->getId())
            ->where('companies.is_deleted', StateEnums::NO->getValue())->distinct();
    }

    /**
     * User city relationship.
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(Cities::class, 'city_id');
    }

    /**
     * User state relationship.
     */
    public function state(): BelongsTo
    {
        return $this->belongsTo(States::class, 'state_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(
            Order::class,
            'users_id',
            'id'
        )->orderBy('created_at', 'desc');
    }

    /**
     * User loyalty tier memberships relationship.
     */
    public function loyaltyTierMemberships(): HasMany
    {
        return $this->hasMany(LoyaltyTierMembership::class, 'users_id');
    }

    /**
     * User country relationship.
     */
    public function country(): BelongsTo
    {
        return $this->belongsTo(Countries::class, 'country_id');
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(UserAddress::class, 'users_id');
    }

    public function defaultAddress(): HasOne
    {
        return $this->hasOne(
            UserAddress::class,
            'users_id'
        )->where('is_default', true);
    }

    public function fullName(): string
    {
        return trim((string) $this->firstname . ' ' . (string) $this->lastname);
    }

    public function nameOrEmail(): string
    {
        return $this->fullName() ?: (string) $this->email;
    }

    public function getMainRoleAttribute(): string
    {
        $role = Roles::where('scope', RolesEnums::getScope(app(Apps::class)))->first();

        return $role ? $role->name : '';
    }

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
     * Get the current user information for the running app.
     * @psalm-suppress MixedReturnStatement
     */
    #[Override]
    public function getAppProfile(AppInterface $app): UsersAssociatedApps
    {
        try {
            return UsersAssociatedApps::where('users_id', $this->getId())
                ->where('apps_id', $app->getId())
                ->where('companies_id', AppEnums::GLOBAL_COMPANY_ID->getValue())
                ->firstOrFail();
        } catch (EloquentModelNotFoundException $e) {
            /**
             * until v3 (legacy) is deprecated we have to check or create the user profile the first time
             * @todo remove in v2
             */
            try {
                UsersRepository::belongsToThisApp($this, $app);
            } catch (ModelNotFoundException $e) {
                throw new ModelNotFoundException('User not found in app - ' . $this->getId() . ' - ');
            }
            $userRegisterInApp = new RegisterUsersAppAction($this);
            $userRegisterInApp->execute($this->password);

            throw new ModelNotFoundException('User not found - ' . $this->getId());
        }
    }

    /**
     * Get the current user information for the running app.
     * @psalm-suppress MixedReturnStatement
     */
    public function getCompanyProfile(AppInterface $app, CompanyInterface $company): UsersAssociatedApps
    {
        try {
            return UsersAssociatedApps::where('users_id', $this->getId())
                ->where('apps_id', $app->getId())
                ->where('companies_id', $company->getId())
                ->firstOrFail();
        } catch (EloquentModelNotFoundException $e) {
            throw new ModelNotFoundException('User not found in this company');
        }
    }

    /**
     * CompaniesBranches relationship.
     * @psalm-suppress MixedReturnStatement
     */
    #[Override]
    public function branches(): HasManyThrough
    {
        return $this->hasManyThrough(
            CompaniesBranches::class,
            UsersAssociatedCompanies::class,
            'users_id',
            'id',
            'id',
            'companies_branches_id'
        )->where('companies_branches.is_deleted', StateEnums::NO->getValue());
    }

    /**
     * Role relationship.
     */
    public function role(): HasOne
    {
        return $this->hasOne(Roles::class, 'id', 'roles_id');
    }

    /**
     * notifications.
     * @psalm-suppress MixedReturnStatement
     */
    #[Override]
    public function notifications(): HasMany
    {
        return $this->hasMany(Notifications::class, 'users_id')
            ->where('is_deleted', StateEnums::NO->getValue())
            ->where('apps_id', app(Apps::class)->getId());
    }

    /**
     * User linked sources.
     */
    public function linkedSources(): HasMany
    {
        return $this->hasMany(UserLinkedSources::class, 'users_id');
    }

    /**
     * Expo push notification
     * @return array<int, ExpoPushToken>
     */
    public function routeNotificationForExpo(): array
    {
        $tokens = $this->linkedSources()
            ->whereHas('source', function ($query) {
                $query->where('title', 'expo');
            })
            ->get()
            ->map(function ($source) {
                if (Str::contains($source->source_users_id_text, 'ExponentPushToken')) {
                    return ExpoPushToken::make($source->source_users_id_text);
                }
            })
            ->filter()
            ->values();

        return $tokens->toArray();
    }

    public function channels(): BelongsToMany
    {
        $databaseSocial = config('database.social.database', 'social');

        return $this->belongsToMany(Channel::class, $databaseSocial . '.channel_users', 'users_id', 'channel_id');
    }

    /**
     * Get User's email.
     */
    #[Override]
    public function getEmail(): string
    {
        return $this->email;
    }

    /**
     * Get user by there email address.
     */
    #[Override]
    public static function getByEmail(string $email): self
    {
        $user = self::notDeleted()
            ->where(
                [
                    'email' => $email,
                    'is_deleted' => 0,
                ]
            )->first();

        if (! $user) {
            throw new ModelNotFoundException('No User Found');
        }

        return $user;
    }

    /**
     * is the user active?
     */
    #[Override]
    public function isActive(): bool
    {
        return (bool) $this->user_active;
    }

    /**
     * The column is tinyint on the ecosystem schema and char(1) 'Y'/'N' on the legacy ones.
     */
    #[Override]
    public function isBanned(): bool
    {
        return in_array($this->banned, [1, '1', 'Y'], true);
    }

    /**
     * Set hashtable settings table, userConfig ;).
     */
    protected function createSettingsModel(): void
    {
        $this->settingsModel = new UserConfig();
    }

    /**
     * A company owner is the first person that register this company
     * This only ocurred when signing up the first time, after that all users invites
     * come with a default_company id attached.
     */
    public function isFirstSignup(): bool
    {
        return empty($this->default_company);
    }

    public function defaultCompany(): int
    {
        return $this->currentCompanyId();
    }

    public function defaultCompanyBranch(): int
    {
        return $this->currentBranchId();
    }

    public function defaultCompanyUuid(): string
    {
        $companyId = $this->currentCompanyId();

        return $companyId > 0 ? Companies::getById($companyId)->uuid : '';
    }

    public function defaultCompanyBranchUuid(): string
    {
        $branchId = $this->currentBranchId();

        return $branchId > 0 ? CompaniesBranches::getById($branchId)->uuid : '';
    }

    /**
     * What the current company the users is logged in with
     * in this current session?
     * @psalm-suppress MixedReturnStatement
     */
    public function currentCompanyId(): int
    {
        $locationBranch = LocationContext::branchFor($this);

        if ($locationBranch !== null && $locationBranch->companies_id > 0) {
            return (int) $locationBranch->companies_id;
        }

        $companyId = (int) ($this->get(Companies::cacheKey()) ?? $this->default_company);

        if ($companyId === 0) {
            $company = $this->companies()->first();

            if ($company !== null) {
                $companyId = (int) $company->getId();
                $this->default_company = $companyId;
                $this->default_company_branch = (int) ($company->branches()->first()?->getId() ?? 0);
                $this->saveQuietly();
            }
        }

        return $companyId;
    }

    /**
     * What the current branch the users is logged in with.
     * @psalm-suppress MixedReturnStatement
     */
    public function currentBranchId(): int
    {
        $branchId = LocationContext::branchFor($this)?->getId();

        $companyId = $this->currentCompanyId();
        if ($companyId === 0) {
            return $this->default_company_branch;
        }

        $branchId = (int) ($branchId ?? $this->get($this->getCurrentCompany()->branchCacheKey()));

        return $branchId > 0 ? $branchId : $this->default_company_branch;
    }

    /**
     * Get the current company in the user session.
     */
    #[Override]
    public function getCurrentCompany(): CompanyInterface
    {
        try {
            return Companies::getById($this->currentCompanyId());
        } catch (EloquentModelNotFoundException $e) {
            throw new InternalServerErrorException(
                'No default company app configured for this user on
                the current app ' . app(Apps::class)->name . ',
                please contact support'
            );
        }
    }

    /**
     * Get the current company in the user session.
     */
    #[Override]
    public function getCurrentBranch(): CompaniesBranches
    {
        try {
            return CompaniesBranches::getById($this->currentBranchId());
        } catch (EloquentModelNotFoundException $e) {
            throw new InternalServerErrorException(
                'No default company app configured
                for this user on the current app ' . app(Apps::class)->name . ',
                please contact support'
            );
        }
    }

    public function getStripeAccount(AppInterface $app): AppsStripeCustomer
    {
        return AppsStripeCustomer::firstOrCreate([
            'users_id' => $this->getId(),
            'companies_id' => 0,
            'apps_id' => $app->getId(),
        ]);
    }

    /**
     * unReadNotification.
     */
    public function unReadNotification(): Collection
    {
        return $this->notifications()->where('read', 0)->get();
    }

    /**
     * Returns the token for the email; only its hash is stored.
     */
    public function generateForgotHash(AppInterface $app): string
    {
        $token = PasswordResetToken::issue();
        $user = $this->getAppProfile($app);
        $user->user_activation_forgot = PasswordResetToken::hash($token);
        $user->updateOrFail();

        return $token;
    }

    public function changePassword(string $currentPassword, string $newPassword, AppInterface $app): bool
    {
        $user = $this->getAppProfile($app);

        if (! Hash::check($currentPassword, (string) $user->password)) {
            throw new AuthenticationException('Current password is incorrect');
        }

        if (Hash::check($newPassword, (string) $user->password)) {
            throw new AuthenticationException('The new password cannot be the same as your current password');
        }

        return $this->resetPassword($newPassword, $app);
    }

    /**
     * Generate a hash password and updated for the user model.
     */
    /**
     * `onlyThisApp` is for an app owner or app key changing a user's password: the global record seeds
     * the user's profile in every other app on first login, so it stays the user's own to change.
     */
    public function resetPassword(string $newPassword, AppInterface $app, bool $onlyThisApp = false): bool
    {
        $user = $this->getAppProfile($app);
        $user->password = Hash::make($newPassword);
        $user->user_activation_forgot = null;
        // Wrong tries at the old password would otherwise keep the new one locked out.
        $user->user_login_tries = 0;
        $user->user_last_login_try = 0;

        /**
         * Update the legacy user model with the new password and activation hash.
         * @todo remove once we shut down the legacy apis
         */
        if (! $onlyThisApp) {
            $this->password = $user->password;
            $this->user_activation_forgot = null;
        }

        return DB::transaction(function () use ($user, $app, $onlyThisApp) {
            $user->saveOrFail();

            if (! $onlyThisApp) {
                $this->saveOrFail();
            }

            $this->fireWorkflow(
                WorkflowEnum::AFTER_FORGOT_PASSWORD->value,
                true,
                [
                    'app' => $app,
                    'profile' => $user,
                ]
            );

            return true;
        });
    }

    public function updateDisplayName(string $displayName, AppInterface $app): bool
    {
        $user = $this->getAppProfile($app);

        $validator = Validator::make(
            ['displayname' => $displayName],
            ['displayname' => 'required|unique:users_associated_apps,displayname,NULL,users_id,apps_id,' . $app->getId()]
        );

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $user->displayname = $displayName;

        /**
         * @todo, we will update legacy user displayname until we migrate them over to graph
         */
        $this->displayname = $displayName;
        $this->updateOrFail();

        return $user->updateOrFail();
    }

    /**
     * `onlyThisApp` is for an app owner or app key changing a user's email: see resetPassword().
     */
    public function updateEmail(string $email, AppInterface $app, bool $onlyThisApp = false): bool
    {
        //@todo in the future we should remove this validation and use only the one in the app
        if (! $onlyThisApp) {
            $validator = Validator::make(
                ['email' => $email],
                ['email' => 'required|email|unique:users,email,' . $this->id]
            );

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }
        }

        $user = $this->getAppProfile($app);

        $validator = Validator::make(
            ['email' => $email],
            [
                'email' => [
                    'required',
                    'email',
                    Rule::unique('users_associated_apps')->ignore($this->id, 'users_id')
                        ->where(function ($query) use ($app) {
                            return $query->where('apps_id', $app->getId());
                        }),
                ],
            ]
        );

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $user->email = $email;
        $user->updateOrFail();

        if ($onlyThisApp) {
            return true;
        }

        $this->email = $email;

        return $this->saveOrFail();
    }

    /**
     * Owner of the app the request's app key belongs to.
     */
    #[Override]
    public function isAppOwner(): bool
    {
        return app()->bound(AppKey::class) && $this->isOwnerOf(app(AppKey::class)->app);
    }

    /**
     * Read in the app's own Bouncer scope: the scope the request mounted can belong to another app.
     */
    public function isOwnerOf(AppInterface $app): bool
    {
        return (bool) Bouncer::scope()->onceTo(
            RolesEnums::getScope($app),
            fn () => $this->isAn(RolesEnums::OWNER->value)
        );
    }

    /**
     * Bouncer's role cache is per scope and assign() never clears it, so the refresh must run in here.
     */
    public function assignOwnerOf(AppInterface $app): void
    {
        Bouncer::scope()->onceTo(RolesEnums::getScope($app), function (): void {
            $this->assign(RolesEnums::OWNER->value);
            Bouncer::refreshFor($this);
        });
    }

    public function isMemberOf(CompanyInterface $company): bool
    {
        return UsersAssociatedCompanies::where('users_id', $this->getId())
            ->where('companies_id', $company->getId())
            ->where('is_deleted', StateEnums::NO->getValue())
            ->exists();
    }

    #[Override]
    public function isAdmin(): bool
    {
        return $this->isAppOwner() || $this->isAn(RolesEnums::ADMIN->value) || $this->isAn(RolesEnums::OWNER->value);
    }

    /**
     * list of abilities name for this user.
     */
    public function getAbilitiesList(): array
    {
        /**
         * @psalm-suppress InvalidTemplateParam
         */
        $mapAbilities = $this->getAbilities()->map(function ($ability) {
            return $ability->name;
        });

        if ($this->isAn((string) DefaultRoles::ADMIN->getValue())) {
            $mapAbilities->prepend('*');
        }

        return $mapAbilities->all();
    }

    public function getAppDisplayName(): string
    {
        $user = $this->getAppProfile(app(Apps::class));

        return $user->displayname ?? $this->displayname ?? '';
    }

    public function getAppIsVerified(): bool
    {
        $user = $this->getAppProfile(app(Apps::class));

        return (bool) $user->is_verified;
    }

    public function getAppEmail(): string
    {
        $user = $this->getAppProfile(app(Apps::class));

        return ! empty($user->email) ? $user->email : $this->email;
    }

    public function getAppIsActive(): bool
    {
        $user = $this->getAppProfile(app(Apps::class));

        return (bool) $user->is_active;
    }

    public function getAppWelcome(): bool
    {
        $user = $this->getAppProfile(app(Apps::class));

        return (bool) $user->welcome;
    }

    public function runVerifyTwoFactorAuth(?AppInterface $app = null): bool
    {
        $app = $app ?? app(Apps::class);
        $user = $this->getAppProfile($app);
        $twoFactorKey = $this->getCurrentDeviceId() ? UserConfigEnum::TWO_FACTOR_AUTH_30_DAYS->value . '-' . $this->getCurrentDeviceId() : UserConfigEnum::TWO_FACTOR_AUTH_30_DAYS->value;

        if ($app && ! $app->get('DISABLE_TWO_FACTOR_AUTH')) {
            return false;
        }

        if (! $this->get($twoFactorKey) && $user->phone_verified_at && now()->subDays(7)->lte(new Carbon($user->phone_verified_at))) {
            return false;
        }

        /**
         * @todo user config per app
         */
        return ! ((bool) $this->get($twoFactorKey)
            && $user->phone_verified_at && now()->subDays(30)->lte(new Carbon($user->phone_verified_at)));
    }

    public function getPhoto(): ?FilesystemEntities
    {
        $app = app(Apps::class);
        $defaultAvatarId = $app->get(AppSettingsEnums::DEFAULT_USER_AVATAR->getValue());

        return $this->getFileByName('photo') ?: ($defaultAvatarId ? FilesystemEntitiesRepository::getFileFromEntityById($defaultAvatarId) : null);
    }

    public function getSocialInfo(): array
    {
        $app = app(Apps::class);
        $socialCount = $this->getFollowersCount($app);
        $currentUser = auth()->user();

        return [
            'total_message' => $this->getAppProfile($app)->total_messages_count,
            'total_like' => 0,
            'total_followers' => $socialCount['users_followers_count'] ?? 0,
            'total_following' => $socialCount['users_following_count'] ?? 0,
            'total_blocked' => 0,
            'is_following' => $currentUser && ($currentUser->getId() !== $this->getId()) ? $currentUser->isFollowing($this, $app) : false,
            'is_blocked' => $currentUser && ($currentUser->getId() !== $this->getId()) ? $currentUser->isBlocked($this, $app) : false,
            'total_list' => 0,
            'unread_notifications' => $this->getUnreadNotificationsCount($app),
        ];
    }

    public static function getByIdFromCompany(mixed $id, CompanyInterface $company): self
    {
        try {
            return self::where('id', $id)
                ->whereRelation('companies', 'companies.id', $company->getId())
                ->notDeleted()
                ->firstOrFail();
        } catch (ModelNotFoundException $e) {
            //we want to expose the not found msg
            throw new ExceptionsModelNotFoundException($e->getMessage());
        }
    }

    /**
     * Get the user alternative email because for whatever reason
     * during the integration the email we get is not a real user email to
     * work with forgot password.
     */
    public function getAlternativeEmail(): ?string
    {
        return $this->get('contact_email');
    }

    public static function searchableIndex(): string
    {
        return 'users_index_';
    }

    public function shouldBeSearchable(): bool
    {
        return ! $this->isDeleted() && $this->isActive() && $this->banned == 0;
    }

    public function toSearchableArray(): array
    {
        return [
            'id' => (string) $this->getId(),
            'firstname' => $this->firstname,
            'lastname' => $this->lastname,
            'displayname' => $this->displayname,
            'email' => $this->email,
            'apps' => $this->apps->pluck('id')->toArray(),
            'companies' => $this->companies->pluck('id')->toArray(),
            'user_active' => (bool) $this->user_active,
            'created_at' => $this->isTypesense() ? $this->created_at->timestamp : $this->created_at->toDateTimeString(),
        ];
    }

    public function searchableAs(): string
    {
        $customIndex = $this->app ? $this->app->get('app_custom_users_index') : null;

        return $customIndex ?: config('scout.prefix') . '_users';
    }

    public static function search($query = '', $callback = null)
    {
        $query = self::traitSearch($query, $callback)->whereIn('apps', [app(Apps::class)->getId()]);
        $user = auth()->user();
        if ($user instanceof UserInterface && ! $user->isAppOwner()) {
            $query->whereIn('companies', [$user->currentCompanyId()]);
        }

        if ($query->model->isTypesense()) {
            $query->options([
                'query_by' => 'firstname,lastname,displayname,email',
            ]);
        }

        return $query;
    }

    public function setCurrentDeviceId(?string $deviceId = null): void
    {
        $this->currentDeviceId = $deviceId;
    }

    public function getCurrentDeviceId(): ?string
    {
        return $this->currentDeviceId;
    }

    /**
     * The Typesense schema to be created for the Users model.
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
                    'name' => 'firstname',
                    'type' => 'string',
                    'sort' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'lastname',
                    'type' => 'string',
                    'sort' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'displayname',
                    'type' => 'string',
                    'sort' => true,
                ],
                [
                    'name' => 'email',
                    'type' => 'string',
                ],
                [
                    'name' => 'apps',
                    'type' => 'int64[]',
                    'facet' => true,
                ],
                [
                    'name' => 'companies',
                    'type' => 'int64[]',
                    'facet' => true,
                ],
                [
                    'name' => 'uuid',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'roles_id',
                    'type' => 'int64',
                    'optional' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'default_company',
                    'type' => 'int64',
                    'optional' => true,
                ],
                [
                    'name' => 'default_company_branch',
                    'type' => 'int64',
                    'optional' => true,
                ],
                [
                    'name' => 'city_id',
                    'type' => 'int64',
                    'optional' => true,
                ],
                [
                    'name' => 'state_id',
                    'type' => 'int64',
                    'optional' => true,
                ],
                [
                    'name' => 'country_id',
                    'type' => 'int64',
                    'optional' => true,
                ],
                [
                    'name' => 'user_active',
                    'type' => 'bool',
                    'facet' => true,
                ],
                [
                    'name' => 'banned',
                    'type' => 'string',
                    'optional' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'timezone',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'language',
                    'type' => 'string',
                    'optional' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'phone_number',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'cell_phone_number',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'location',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'karma',
                    'type' => 'int64',
                    'optional' => true,
                    'sort' => true,
                ],
                [
                    'name' => 'votes',
                    'type' => 'int64',
                    'optional' => true,
                    'sort' => true,
                ],
                [
                    'name' => 'votes_points',
                    'type' => 'int64',
                    'optional' => true,
                    'sort' => true,
                ],
                [
                    'name' => 'is_deleted',
                    'type' => 'bool',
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
                    'optional' => true,
                ],
            ],
            'default_sorting_field' => 'created_at',
            'enable_nested_fields' => true,
        ];
    }

    public function getRolesToArray(): array
    {
        //$app = app(Apps::class);
        //Bouncer::scope()->to(RolesEnums::getScope($app));

        if ($this->relationLoaded('roles')) {
            return $this->roles->toArray();
        }

        return $this->getRoles()->toArray();
    }

    public function getUnreadNotificationsCount(?AppInterface $app = null): int
    {
        return (int) ($this->getAppProfile($app ?? app(Apps::class))->unread_notifications_count ?? 0);
    }

    #[Override]
    public function toTemplateData(): array
    {
        try {
            $branchName = $this->getCurrentBranch()->name;
        } catch (Throwable) {
            $branchName = null;
        }

        return [
            'id' => $this->getId(),
            'uuid' => $this->uuid,
            'firstname' => $this->firstname,
            'lastname' => $this->lastname,
            'displayname' => $this->displayname,
            'email' => $this->email,
            'phone_number' => $this->phone_number,
            'cell_phone_number' => $this->cell_phone_number,
            'timezone' => $this->timezone,
            'language' => $this->language,
            'current_branch' => ['name' => $branchName],
        ];
    }
}
