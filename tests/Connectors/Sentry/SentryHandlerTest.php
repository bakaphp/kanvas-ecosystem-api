<?php

declare(strict_types=1);

namespace Tests\Connectors\Sentry;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Sentry\Enums\ConfigurationEnum;
use Kanvas\Connectors\Sentry\Handlers\SentryHandler;
use Kanvas\Connectors\Sentry\SentrySignalAdapter;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Regions\Models\Regions;
use Kanvas\Workflow\Models\ReceiverWebhook;
use PHPUnit\Framework\Attributes\Group;
use Tests\Intelligence\NervousSystem\Orchestrator\Concerns\MakesMeetingRoutingFixtures;
use Tests\TestCase;

class SentryHandlerTest extends TestCase
{
    use DatabaseTransactions;
    use MakesMeetingRoutingFixtures;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'workflow', 'intelligence'];

    /**
     * @param array<string, mixed> $data
     */
    private function handler(Companies $company, array $data): SentryHandler
    {
        return new SentryHandler(
            app: app(Apps::class),
            company: $company,
            region: Regions::query()->where('apps_id', app(Apps::class)->getId())->first()
                ?? Regions::query()->firstOrFail(),
            data: $data,
        );
    }

    private function receiver(Companies $company): ReceiverWebhook
    {
        return $this->orchestratorReceiver(
            app(Apps::class),
            $company,
            $this->testUser(),
            ['signal_source' => 'read_ai']
        );
    }

    public function testSetupKeepsTheSecretEncryptedAndHandsBackTheReceiverUrl(): void
    {
        $company = $this->freshCompany();
        $receiver = $this->receiver($company);
        $handler = $this->handler($company, ['client_secret' => ' test-client-secret ']);

        $this->assertTrue($handler->setup());

        $this->assertSame('test-client-secret', $company->get(ConfigurationEnum::CLIENT_SECRET->value));
        $this->assertTrue($company->isSecret(ConfigurationEnum::CLIENT_SECRET->value));
        $this->assertSame('error', $company->get(ConfigurationEnum::MIN_LEVEL->value));
        $this->assertSame(
            SentrySignalAdapter::DEFAULT_DAILY_CAP,
            (int) $company->get(ConfigurationEnum::DAILY_SIGNAL_CAP->value)
        );
        $this->assertSame(['webhook_url' => $receiver->getUrl()], $handler->persistedConfig());
    }

    #[Group('serial')]
    public function testRollbackPreservesConnectedIntegration(): void
    {
        $migration = require database_path('migrations/Workflow/2026_12_21_100000_add_sentry_integration.php');
        $migration->up();
        $workflow = DB::connection('workflow');
        $id = $workflow->table('integrations')->where('name', 'sentry')->where('apps_id', 0)->value('id');
        $connection = [
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->freshCompany()->getId(),
            'integrations_id' => $id,
            'status_id' => $workflow->table('status')->where('apps_id', 0)->value('id'),
            'region_id' => 0,
        ];
        $workflow->table('integration_companies')->insert($connection);

        $migration->down();

        $this->assertDatabaseHas('integrations', ['id' => $id], 'workflow');
        $this->assertDatabaseHas('integration_companies', $connection, 'workflow');
    }

    public function testSetupRejectsAnInactiveReceiver(): void
    {
        $company = $this->freshCompany();
        $receiver = $this->receiver($company);
        $receiver->is_active = false;
        $receiver->save();
        $handler = $this->handler($company, ['client_secret' => 'placeholder']);

        try {
            $handler->setup();
            $this->fail('Setup must reject an inactive receiver.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Activate the company orchestrator receiver', $e->getMessage());
        }

        $this->assertFalse((bool) $receiver->refresh()->is_active);
        $this->assertSame([], $handler->persistedConfig());
        $this->assertNull($company->get(ConfigurationEnum::CLIENT_SECRET->value));
    }

    public function testSetupTakesALevelAndACap(): void
    {
        $company = $this->freshCompany();
        $this->receiver($company);

        $data = ['client_secret' => 's', 'min_level' => 'Warning', 'daily_signal_cap' => '5'];
        $this->handler($company, $data)->setup();

        $this->assertSame('warning', $company->get(ConfigurationEnum::MIN_LEVEL->value));
        $this->assertSame(5, (int) $company->get(ConfigurationEnum::DAILY_SIGNAL_CAP->value));
    }

    public function testBadInputFailsTheConnectionAndKeepsNothing(): void
    {
        $company = $this->freshCompany();
        $this->receiver($company);

        $refused = [
            [],
            ['client_secret' => true],
            ['client_secret' => ['invalid']],
            ['client_secret' => 's', 'min_level' => []],
            ['client_secret' => 's', 'daily_signal_cap' => false],
            ['client_secret' => 's', 'min_level' => 'loud'],
            ['client_secret' => 's', 'daily_signal_cap' => '-1'],
        ];

        foreach ($refused as $data) {
            try {
                $this->handler($company, $data)->setup();
                $this->fail('Bad setup input must fail the connection.');
            } catch (ValidationException) {
            }
        }

        $this->assertNull($company->get(ConfigurationEnum::CLIENT_SECRET->value));
    }

    public function testDisconnectingRemovesTheSettings(): void
    {
        $company = $this->freshCompany();
        $this->receiver($company);
        $handler = $this->handler($company, ['client_secret' => 's']);

        $handler->setup();
        $handler->teardown();

        $this->assertNull($company->get(ConfigurationEnum::CLIENT_SECRET->value));
        $this->assertNull($company->get(ConfigurationEnum::MIN_LEVEL->value));
        $this->assertNull($company->get(ConfigurationEnum::DAILY_SIGNAL_CAP->value));
    }
}
