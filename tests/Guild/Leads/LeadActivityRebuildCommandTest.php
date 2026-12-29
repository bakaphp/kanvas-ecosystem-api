<?php

declare(strict_types=1);

namespace Tests\Guild\Leads;

use App\Console\Commands\Analytics\ReportingRebuildCommand;
use Baka\Contracts\AppInterface;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Kanvas\Analytics\Reporting\Contracts\RefreshableReportInterface;
use Kanvas\Analytics\Reporting\Enums\ReportGrainEnum;
use Kanvas\Analytics\Reporting\LeadActivity\LeadActivityDefinition;
use Kanvas\Analytics\Reporting\LeadActivity\LeadActivityKindEnum;
use Kanvas\Analytics\Reporting\LeadActivity\LeadActivityProvider;
use Kanvas\Analytics\Reporting\Services\ReportRefreshService;
use Kanvas\Analytics\Reporting\Support\ReportRegistry;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Concerns\FillsLeadActivity;
use Tests\Concerns\SeedsLeadActivitySources;
use Tests\TestCase;

/**
 * `kanvas:reporting-rebuild --since`, as the schedule runs it for the lead activity table.
 *
 * Serial: the table is registered by an app setting, which lives in Redis shared by every worker.
 */
#[Group('serial')]
final class LeadActivityRebuildCommandTest extends TestCase
{
    use DatabaseTransactions;
    use FillsLeadActivity;
    use SeedsLeadActivitySources;

    private const array SCHEDULED = [
        '--all-apps' => true,
        '--model' => LeadActivityDefinition::MODEL,
        '--since' => '20m',
    ];

    protected $connectionsToTransact = [
        null,
        'ecosystem',
        'crm',
        'social',
        'workflow',
        'event',
        'action_engine',
        'intelligence',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00', 'UTC'));
        $this->seedDealer();
        $this->trackLeadActivity($this->kanvasApp, $this->company);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->kanvasApp->del(LeadActivityProvider::APP_SETTING);
        $this->clearLeadActivity();

        parent::tearDown();
    }

    public function testTheTableIsRegisteredOnlyForAnAppThatTurnedTheDashboardOn(): void
    {
        $this->assertArrayNotHasKey(LeadActivityDefinition::MODEL, new ReportRegistry()->for($this->kanvasApp));

        $this->kanvasApp->set(LeadActivityProvider::APP_SETTING, 1);

        $this->assertArrayHasKey(LeadActivityDefinition::MODEL, new ReportRegistry()->for($this->kanvasApp));
    }

    public function testAllAppsRunsTheLookBackForEveryAppThatTurnedTheDashboardOn(): void
    {
        $this->kanvasApp->set(LeadActivityProvider::APP_SETTING, 1);
        $send = $this->send($this->lead('2026-12-15 14:00:00'), $this->sms, '2026-12-20 11:50:00');

        $this->artisan('kanvas:reporting-rebuild', self::SCHEDULED)->assertSuccessful();

        $this->assertEquals('ai_message', $this->activityRow(LeadActivityKindEnum::AI_MESSAGE, $send)->kind);
        $this->assertTrue(
            Carbon::now()->equalTo(
                new ReportRefreshService()->filledAt(new LeadActivityDefinition(), $this->kanvasApp, $this->company)
            ),
            'the run stamps when the table was last filled'
        );
    }

    public function testAnAppWithTheDashboardOffIsLeftAlone(): void
    {
        $this->send($this->lead('2026-12-15 14:00:00'), $this->sms, '2026-12-20 11:50:00');
        $this->syncLeadActivityTable($this->kanvasApp);

        $this->artisan('kanvas:reporting-rebuild', self::SCHEDULED)->assertSuccessful();

        $this->assertSame([], $this->leadActivityRows($this->kanvasApp, $this->company));
    }

    public function testSinceLeavesOutAReportWithNoLookBackAndRemovesNothing(): void
    {
        $lead = $this->lead('2026-12-15 14:00:00');
        $older = $this->send($lead, $this->sms, '2026-12-18 15:00:00');
        $this->fillLeadActivity($this->kanvasApp, $this->company);
        // A full rebuild started now would prune every row written before it.
        LeadActivityDefinition::query($this->kanvasApp, $this->company)
            ->update(['refreshed_at' => '2026-12-18 16:00:00']);
        $recent = $this->send($lead, $this->sms, '2026-12-20 11:50:00');

        $this->useCommand(new class () extends ReportingRebuildCommand {
            protected function definitions(Apps $app): array
            {
                return [
                    'whole_only' => new class () implements RefreshableReportInterface {
                        public function model(): string
                        {
                            return 'whole_only';
                        }

                        public function label(): string
                        {
                            return 'Rebuilt whole';
                        }

                        public function grain(): ReportGrainEnum
                        {
                            return ReportGrainEnum::LEAD_ACTIVITY;
                        }

                        public function primaryKey(): string
                        {
                            return 'id';
                        }

                        public function columns(): array
                        {
                            return [];
                        }

                        public function rowsFor(AppInterface $app, Companies $company, ?array $ids = null): iterable
                        {
                            throw new RuntimeException('a report with no look-back must not run under --since');
                        }

                        public function invalidatedBy(): array
                        {
                            return [];
                        }
                    },
                    LeadActivityDefinition::MODEL => new LeadActivityDefinition(),
                ];
            }
        });

        $this->artisan('kanvas:reporting-rebuild', [
            'app_id' => $this->kanvasApp->getId(),
            '--company' => $this->company->getId(),
            '--since' => '20m',
        ])->assertSuccessful();

        $this->assertEquals($lead->getId(), $this->activityRow(LeadActivityKindEnum::AI_MESSAGE, $recent)->lead_id);
        $this->assertEquals($lead->getId(), $this->activityRow(LeadActivityKindEnum::AI_MESSAGE, $older)->lead_id);
    }

    public function testWithNeitherAnAppIdNorAllAppsNothingRuns(): void
    {
        $this->kanvasApp->set(LeadActivityProvider::APP_SETTING, 1);
        $this->send($this->lead('2026-12-15 14:00:00'), $this->sms, '2026-12-20 11:50:00');
        $this->syncLeadActivityTable($this->kanvasApp);

        $this->artisan('kanvas:reporting-rebuild', ['--since' => '20m'])->assertFailed();

        $this->assertSame([], $this->leadActivityRows($this->kanvasApp, $this->company));
    }

    public function testALookBackThatCannotBeReadIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->artisan('kanvas:reporting-rebuild', [
            'app_id' => $this->kanvasApp->getId(),
            '--since' => 'recently',
        ])->run();
    }

    private function useCommand(ReportingRebuildCommand $command): void
    {
        $this->app->make(Kernel::class)->registerCommand($command);
    }
}
