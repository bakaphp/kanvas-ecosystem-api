<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\BrushCrazy;

use Baka\Http\SafeUrlFetcher;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Actions\CreateCompaniesAction;
use Kanvas\Companies\DataTransferObject\Company as CompanyData;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\BrushCrazy\Actions\ResolveStudioContextsAction;
use Kanvas\Connectors\BrushCrazy\Enums\ConfigurationEnum;
use Kanvas\Connectors\BrushCrazy\Handlers\BrushCrazyHandler;
use Kanvas\Connectors\BrushCrazy\Support\DefaultRegion;
use Kanvas\Connectors\BrushCrazy\Workflows\Activities\PushCancellationToBrushCrazyActivity;
use Kanvas\Connectors\BrushCrazy\Workflows\Activities\PushPaidOrderToBrushCrazyActivity;
use Kanvas\Connectors\BrushCrazy\Workflows\Activities\PushRefundToBrushCrazyActivity;
use Kanvas\Connectors\BrushCrazy\Workflows\Activities\PushRsvpToBrushCrazyActivity;
use Kanvas\Connectors\BrushCrazy\Workflows\Activities\PushUserToBrushCrazyActivity;
use Kanvas\Enums\AppSettingsEnums;
use Kanvas\Event\Events\Models\EventVersion;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Enums\StatusEnum;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Integrations\Actions\CreateIntegrationCompanyAction;
use Kanvas\Workflow\Integrations\DataTransferObject\IntegrationsCompany;
use Kanvas\Workflow\Integrations\Models\Status;
use Kanvas\Workflow\Models\Integrations;
use Kanvas\Workflow\Rules\Actions\WireRuleAction;
use RuntimeException;

/**
 * Everything a fresh app needs to run BrushCrazy, in the order it depends on, and safe to re-run:
 * the integration row, the customers company, the source database settings (tested), the studio
 * companies with an active integration each (a push finds its integration by the company and its
 * default region, and runs nothing without one), the mirror receivers, the write-back settings,
 * the site's reset link and, with --push-rules, the rules that push site changes to BrushCrazy.
 *
 * The push rules are opt-in on purpose: wired before the customer import has recorded each login's
 * agreed state, the first `updated` of an existing customer pushes the Kanvas copy over a newer one
 * in BrushCrazy. Run the import, then this again with --push-rules.
 */
class SetupBrushCrazyAppCommand extends Command
{
    use KanvasJobsTrait;

    private const string RDS_CA_BUNDLE = 'https://truststore.pki.rds.amazonaws.com/us-east-2/us-east-2-bundle.pem';

    private const array INTEGRATION_FIELDS = [
        'brushcrazy_db_host' => ['type' => 'text', 'required' => true],
        'brushcrazy_db_database' => ['type' => 'text', 'required' => true],
        'brushcrazy_db_port' => ['type' => 'text', 'required' => false],
        'brushcrazy_db_username' => ['type' => 'text', 'required' => true],
        'brushcrazy_db_password' => ['type' => 'password', 'required' => true],
        'brushcrazy_db_ssl_ca' => ['type' => 'text', 'required' => false],
        'brushcrazy_studio_mode' => ['type' => 'text', 'required' => false],
        'brushcrazy_media_base_url' => ['type' => 'text', 'required' => false],
        'brushcrazy_default_timezone' => ['type' => 'text', 'required' => false],
        'brushcrazy_default_currency' => ['type' => 'text', 'required' => false],
    ];

    protected $signature = 'kanvas:brushcrazy-setup
                            {app_id : The application ID}
                            {user_id : Owner of the companies, receivers and rules it creates}
                            {--db-host= : BrushCrazy MySQL host (kept from the app when omitted)}
                            {--db-port=3306}
                            {--db-database=BrushCrazyProd}
                            {--db-username=kanvas_mirror}
                            {--db-password= : Asked for when omitted and the app has none}
                            {--db-ssl-ca-url=' . self::RDS_CA_BUNDLE . ' : PEM bundle stored in the settings; the region bundle, the global one does not fit}
                            {--media-base-url=https://s3.us-east-2.amazonaws.com/brushcrazy.com-files}
                            {--timezone=America/Denver}
                            {--currency=USD}
                            {--customers-company=BrushCrazy Customers : Company every customer login joins}
                            {--api-url=https://brushcrazy.com : BrushCrazy site root for the write-back, without /api}
                            {--api-secret= : Must equal KANVAS_PUSH_SECRET in BrushCrazy; kept from the app, else generated and printed}
                            {--live : Turn the write-back on (BRUSHCRAZY_API_DRY_RUN off)}
                            {--dry-run : Turn the write-back off again; neither flag keeps what the app has, dry on a first setup}
                            {--site-url= : The new public site, for the password reset link (e.g. https://brushcrazy.com)}
                            {--push-rules : Also wire the site-to-BrushCrazy push rules (after the customer import)}
                            {--skip-studios : Do not run the studios import (companies already created)}';

    protected $description = 'Set up a Kanvas app for BrushCrazy: integration, settings, studio and customer companies, receivers, write-back and push rules';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);
        $user = Users::getById((int) $this->argument('user_id'));
        $active = Status::where('slug', StatusEnum::ACTIVE->value)->where('apps_id', 0)->firstOrFail();

        $integration = $this->integration();
        $this->info("Integration #{$integration->getId()} ({$integration->name})");

        $customers = $this->customersCompany($app, $user);
        $branchId = (int) $customers->branch()->firstOrFail()->getId();
        $this->info("Customers company #{$customers->getId()}, branch #{$branchId}");

        $config = $this->databaseConfig($app);
        $handler = new BrushCrazyHandler(
            app: $app,
            company: $customers,
            region: DefaultRegion::for($app, $user, $customers),
            data: $config,
            integration: $integration
        );

        if (! $handler->setup()) {
            $this->error('Could not connect to the BrushCrazy database with these settings; nothing else was set up.');

            return self::FAILURE;
        }

        $this->info('BrushCrazy database: connection OK');
        $persisted = $handler->persistedConfig();
        $this->activate(
            $app,
            $user,
            $integration,
            $customers,
            $config,
            $persisted,
            $active
        );

        $this->call('kanvas:workflow-sync-actions');

        if (! $this->option('skip-studios')) {
            $this->call('kanvas:brushcrazy-import', [
                'app_id' => $app->getId(),
                'user_id' => $user->getId(),
                '--entity' => 'studios',
            ]);
        }

        foreach (new ResolveStudioContextsAction($app, $user)->execute() as $studioId => $context) {
            $this->activate(
                $app,
                $user,
                $integration,
                $context->company,
                $config,
                $persisted,
                $active
            );
            $this->line("  studio {$studioId}: company #{$context->company->getId()} ({$context->company->name})");
        }

        // Prints KANVAS_MIRROR_RECEIVERS for BrushCrazy's .env.
        $this->call('kanvas:brushcrazy-import', [
            'app_id' => $app->getId(),
            'user_id' => $user->getId(),
            '--entity' => 'receivers',
            '--show-secrets' => true,
        ]);

        // Numeric ids: a branch uuid in the registration setting is cast to 1 by MySQL and every
        // site signup joins company 1.
        $app->set(ConfigurationEnum::BRUSHCRAZY_CUSTOMER_ACCOUNTS_BRANCH_ID->value, $branchId);
        $app->set(AppSettingsEnums::GLOBAL_USER_REGISTRATION_ASSIGN_GLOBAL_COMPANY->getValue(), $branchId);

        $this->writeBack($app);

        if ($siteUrl = $this->option('site-url')) {
            $app->set(AppSettingsEnums::RESET_LINK_URL->getValue(), rtrim($siteUrl, '/') . '/password/reset');
        }

        if ($this->option('push-rules') && ! $this->wirePushRules($app)) {
            return self::FAILURE;
        }

        $this->nextSteps($app, $user);

        return self::SUCCESS;
    }

    private function integration(): Integrations
    {
        return Integrations::firstOrCreate(
            ['name' => IntegrationsEnum::BRUSHCRAZY->value, 'apps_id' => 0],
            ['config' => self::INTEGRATION_FIELDS, 'handler' => BrushCrazyHandler::class]
        );
    }

    /**
     * Companies are not app-scoped by a column: the owner's same-named company in another app must
     * not be the one this app's customers join, so the lookup goes through the owner's memberships.
     */
    private function customersCompany(Apps $app, Users $user): Companies
    {
        $name = (string) $this->option('customers-company');

        return Companies::query()
            ->where('name', $name)
            ->where('users_id', $user->getId())
            ->whereIn(
                'id',
                UsersAssociatedApps::query()
                    ->where('apps_id', $app->getId())
                    ->where('users_id', $user->getId())
                    ->select('companies_id')
            )
            ->notDeleted()
            ->first()
            ?? new CreateCompaniesAction(new CompanyData(user: $user, name: $name))->execute();
    }

    /**
     * Options win; what the app already holds is kept otherwise, so a re-run to change one value
     * never blanks the password (the handler writes every key it is given).
     */
    private function databaseConfig(Apps $app): array
    {
        $host = $this->option('db-host') ?? $app->get(ConfigurationEnum::BRUSHCRAZY_DB_HOST->value);
        $password = $this->option('db-password')
            ?? $app->get(ConfigurationEnum::BRUSHCRAZY_DB_PASSWORD->value)
            ?? $this->secret('BrushCrazy database password');

        if (empty($host) || empty($password)) {
            throw new RuntimeException('--db-host and --db-password are required on a first setup.');
        }

        return [
            'brushcrazy_db_host' => $host,
            'brushcrazy_db_port' => (string) $this->option('db-port'),
            'brushcrazy_db_database' => $this->option('db-database'),
            'brushcrazy_db_username' => $this->option('db-username'),
            'brushcrazy_db_password' => $password,
            'brushcrazy_db_ssl_ca' => SafeUrlFetcher::fetch((string) $this->option('db-ssl-ca-url')),
            'brushcrazy_studio_mode' => 'company',
            'brushcrazy_media_base_url' => $this->option('media-base-url'),
            'brushcrazy_default_timezone' => $this->option('timezone'),
            'brushcrazy_default_currency' => $this->option('currency'),
        ];
    }

    private function activate(
        Apps $app,
        Users $user,
        Integrations $integration,
        Companies $company,
        array $config,
        array $persisted,
        Status $active
    ): void {
        new CreateIntegrationCompanyAction(
            new IntegrationsCompany(
                app: $app,
                integration: $integration,
                company: $company,
                region: DefaultRegion::for($app, $user, $company),
                config: $config,
                persistedConfig: $persisted,
            ),
            $user,
            $active,
        )->execute();
    }

    private function writeBack(Apps $app): void
    {
        $secret = $this->option('api-secret')
            ?? $app->get(ConfigurationEnum::BRUSHCRAZY_API_SECRET->value)
            ?? bin2hex(random_bytes(32));

        $app->set(ConfigurationEnum::BRUSHCRAZY_API_URL->value, rtrim((string) $this->option('api-url'), '/'));
        $app->set(ConfigurationEnum::BRUSHCRAZY_API_SECRET->value, $secret);

        // Changed only when asked: a re-run to rotate one setting must not quietly stop a live
        // write-back, nor start one. A first setup starts dry.
        $dryRun = match (true) {
            (bool) $this->option('live') => false,
            (bool) $this->option('dry-run') => true,
            default => (bool) ($app->get(ConfigurationEnum::BRUSHCRAZY_API_DRY_RUN->value) ?? true),
        };
        $app->set(ConfigurationEnum::BRUSHCRAZY_API_DRY_RUN->value, $dryRun);

        $this->warn('KANVAS_PUSH_SECRET for BrushCrazy\'s .env: ' . $secret);
        $this->info('Write-back ' . ($dryRun ? 'in dry run (pass --live to write)' : 'LIVE'));
    }

    private function wirePushRules(Apps $app): bool
    {
        $rules = [
            ['BrushCrazy: push paid order', Order::class, WorkflowEnum::AFTER_PAYMENT_INTENT, PushPaidOrderToBrushCrazyActivity::class],
            ['BrushCrazy: push refund', Order::class, WorkflowEnum::AFTER_REFUND, PushRefundToBrushCrazyActivity::class],
            ['BrushCrazy: push RSVP', EventVersion::class, WorkflowEnum::EVENT_VERSIONS_WORKFLOW, PushRsvpToBrushCrazyActivity::class],
            ['BrushCrazy: push cancellation', EventVersion::class, WorkflowEnum::EVENT_VERSIONS_WORKFLOW, PushCancellationToBrushCrazyActivity::class],
            ['BrushCrazy: push new user', Users::class, WorkflowEnum::REGISTERED, PushUserToBrushCrazyActivity::class],
            ['BrushCrazy: push updated user', Users::class, WorkflowEnum::UPDATED, PushUserToBrushCrazyActivity::class],
            ['BrushCrazy: push user after password reset', Users::class, WorkflowEnum::AFTER_FORGOT_PASSWORD, PushUserToBrushCrazyActivity::class],
        ];
        $wired = true;

        foreach ($rules as [$name, $entity, $event, $activity]) {
            $rule = new WireRuleAction(
                app: $app,
                companyId: 0,
                entityClass: $entity,
                ruleTypeName: $event->value,
                activityClass: $activity,
                name: $name,
                description: 'Kanvas to BrushCrazy write-back',
                isAsync: true,
            )->execute();

            if ($rule === null) {
                $this->error(sprintf(WireRuleAction::MISSING_ACTION, class_basename($activity)));
                $wired = false;

                continue;
            }

            $this->info("Rule #{$rule->getId()}: {$name}");
        }

        return $wired;
    }

    private function nextSteps(Apps $app, Users $user): void
    {
        $import = "php artisan kanvas:brushcrazy-import {$app->getId()} {$user->getId()}";

        $this->newLine();
        $this->line('Next, in order (each step is resumable; deploys kill long runs):');
        $this->line("  1. {$import} --entity=catalog --studio=<id>        per studio");
        $this->line("  2. {$import} --entity=calendarables --studio=<id>  per studio");
        $this->line("  3. {$import} --entity=customers --studio=<id> --pause-ms=1000  per studio (makes the logins)");
        $this->line("  4. {$import} --entity=sales --studio=<id> --pause-ms=1000      per studio");
        $this->line("  5. {$import} --entity=registrations --studio=<id>   per studio");
        $this->line("  6. php artisan kanvas:brushcrazy-verify {$app->getId()}");
        $this->line("  7. php artisan kanvas:brushcrazy-setup {$app->getId()} {$user->getId()} --push-rules [--live]");
        $this->line('  BrushCrazy .env: KANVAS_MIRROR_RECEIVERS (above) and KANVAS_PUSH_SECRET, then config:cache + horizon:terminate.');
        $this->line('  Not covered here: Contact Us / Party Request lead receivers per studio, and the site\'s pnpm seed:event-commerce per company.');
    }
}
