<?php

declare(strict_types=1);

namespace Kanvas\Apps\Actions;

use Baka\Traits\KanvasJobsTrait;
use Exception;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Kanvas\AccessControlList\Actions\CreateRoleAction;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\DataTransferObject\AppInput;
use Kanvas\Apps\DataTransferObject\AppKeyInput;
use Kanvas\Apps\Jobs\CreateSystemModuleJob;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Actions\CreateDefaultCompanyForUserAction;
use Kanvas\Companies\Models\Companies;
use Kanvas\Enums\AppSettingsEnums;
use Kanvas\Roles\Models\Roles;
use Kanvas\SystemModules\Actions\CreateInCurrentAppAction;
use Kanvas\Users\Models\Users;

class CreateAppsAction
{
    use KanvasJobsTrait;

    public function __construct(
        protected AppInput $data,
        protected Users $user
    ) {
    }

    public function execute(): Apps
    {
        $app = new Apps();
        DB::transaction(function () use ($app) {
            $app->fill([
                'name' => $this->data->name,
                'url' => $this->data->url,
                'description' => $this->data->description,
                'domain' => $this->data->domain,
                'is_actived' => $this->data->is_actived,
                'ecosystem_auth' => $this->data->ecosystem_auth,
                'payments_active' => $this->data->payments_active,
                'is_public' => $this->data->is_public,
                'domain_based' => $this->data->domain_based,
            ]);
            $app->saveOrFail();

            $this->settings($app);
            $userAssociated = $app->associateUser($this->user, $this->data->is_actived);
            $userAssociated->firstname = $this->user->firstname;
            $userAssociated->lastname = $this->user->lastname;
            $userAssociated->email = $this->user->email;
            $userAssociated->displayname = $this->user->displayname;
            $userAssociated->saveOrFail();

            $this->systemModules($app);
            $this->acl($app);
            $this->createOwnerCompany($app);
            CreateSystemModuleJob::dispatch($app);
            (new CreateAppKeyAction(new AppKeyInput(
                'Default',
                $app,
                $this->user
            )))->execute();
            // createOwnerCompany() leaves the caller's scope current; Owner must land in the new app's.
            $this->user->assignOwnerOf($app);

            //@todo
            $syncEmailTemplate = new SyncEmailTemplateAction($app, $this->user);
            $syncEmailTemplate->execute();
        });
        Artisan::call('kanvas:update-abilities', [
            'app' => $app->key,
        ]);
        Artisan::call('kanvas:update-abilities-templates', [
            'app' => $app->key,
        ]);
        Artisan::call('kanvas:agent:create-default-channel', [
            'app_id' => $app->id,
        ]);

        return $app;
    }

    public function settings(Apps $app): void
    {
        if ($app->settings()->count()) {
            return ;
        }

        $settings = [
            [
                'name' => 'allow_user_registration',
                'value' => '1',
            ], [
                'name' => 'allow_social_auth',
                'value' => '0',
            ], [
                'name' => 'show_notifications',
                'value' => '1',
            ], [
                'name' => 'delete_images_on_empty_files_field',
                'value' => '1',
            ], [
                'name' => AppSettingsEnums::GLOBAL_APP_IMAGES->getValue(),
                'value' => 1,
            ], [
                'name' => AppSettingsEnums::DEFAULT_SIGNUP_ROLE->getValue(),
                'value' => RolesEnums::USER->value,
            ], [
                'name' => 'default_feeds_comments',
                'value' => '3',
            ], [
                'name' => 'notification_from_user_id',
                'value' => $this->user->getId(),
            ], [
                'name' => AppSettingsEnums::ONBOARDING_INVENTORY_SETUP->getValue(),
                'value' => 1,
            ], [
                'name' => AppSettingsEnums::ONBOARDING_GUILD_SETUP->getValue(),
                'value' => 1,
            ], [
                'name' => AppSettingsEnums::ONBOARDING_EVENT_SETUP->getValue(),
                'value' => 1,
            ],
        ];

        foreach ($settings as $key => $value) {
            $app->set($value['name'], $value['value']);
        }
    }

    /**
     * Create the system modules.
     */
    public function systemModules(Apps $app): void
    {
        $modules = [
            Companies::class,
            Users::class,
            Roles::class,
        ];

        foreach ($modules as $module) {
            $createSystemModules = new CreateInCurrentAppAction($app);
            $createSystemModules->execute($module);
        }
    }

    /**
     * Registers the creating user into their brand-new app with a default company, the same
     * bootstrap a self-registering user gets. `CompaniesObserver::created()` and
     * `AssignCompanyAction`'s role lookup both resolve the app via `app(Apps::class)` rather than
     * an explicit parameter, so the container binding (and the Bouncer scope the new app's roles
     * were just created under, in acl()) must point at $app for the duration of the call — then
     * restored, since this runs inside a synchronous request and the binding would otherwise leak
     * into whatever the container resolves next on this worker.
     */
    protected function createOwnerCompany(Apps $app): void
    {
        $previousApp = app(Apps::class);

        $this->overwriteAppService($app);

        try {
            new CreateDefaultCompanyForUserAction($this->user, name: $app->name)->execute();
        } finally {
            $this->overwriteAppService($previousApp);
        }
    }

    /**
     * Add default roles.
     */
    public function acl(Apps $app): void
    {
        $roles = [
            //'Admins',
            RolesEnums::OWNER->value,
            RolesEnums::ADMIN->value, //replace from admins when migration is complete
            RolesEnums::USER->value,
            RolesEnums::MANAGER->value,
            RolesEnums::DEVELOPER->value,
            RolesEnums::INVENTORY_MANAGER->value,
            RolesEnums::ENGAGEMENT_USAGE_REPORT->value,
            RolesEnums::FOLLOW_UP_DEV->value,
            RolesEnums::MISSED_APPOINTMENT_REPORT->value,
        ];

        foreach ($roles as $role) {
            try {
                $roles = Roles::firstOrCreate([
                    'name' => $role,
                    'apps_id' => $app->getId(),
                ], [
                    'companies_id' => 1,
                    'is_active' => 1,
                    'scope' => 0,
                ]);

                $newRole = new CreateRoleAction(
                    $role,
                    $role,
                    $app
                );
                $newRole->execute();
            } catch (Exception $e) {
            }
        }
    }
}
