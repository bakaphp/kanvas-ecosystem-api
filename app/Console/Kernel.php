<?php

namespace App\Console;

use App\Console\Commands\Analytics\Schedules\AnalyticsSchedule;
use App\Console\Commands\Approvals\ExpireApprovalRequestsCommand;
use App\Console\Commands\Communication\Schedules\CommunicationSchedule;
use App\Console\Commands\Connectors\Acumatica\ScheduledAcumaticaSyncCommand;
use App\Console\Commands\Connectors\Brex\PullBrexCommand;
use App\Console\Commands\Connectors\BrushCrazy\Schedules\BrushCrazySchedule;
use App\Console\Commands\Connectors\Dhl\PollDhlTrackingCommand;
use App\Console\Commands\Connectors\HubSpot\ReconcileHubSpotCommand;
use App\Console\Commands\Connectors\Mercury\PullMercuryCommand;
use App\Console\Commands\Connectors\Movipass\ChargeLateOrdersCommand;
use App\Console\Commands\Connectors\Movipass\CheckExpiringOrdersCommand;
use App\Console\Commands\Connectors\Movipass\ExpireUnusedParkingVisitsCommand;
use App\Console\Commands\Connectors\Notifications\MailCaddieLabCommand;
use App\Console\Commands\Connectors\OpenClaw\CollectAgentTelemetryCommand;
use App\Console\Commands\Connectors\SalesAssist\Supervisor\DispatchSupervisorReviewsCommand;
use App\Console\Commands\Connectors\SalesAssist\Supervisor\SendSupervisorDigestCommand;
use App\Console\Commands\Connectors\VinSolution\CheckSessionHealthCommand;
use App\Console\Commands\Connectors\VinSolution\ReconcileAppointmentsCommand as ReconcileVinSolutionAppointmentsCommand;
use App\Console\Commands\Connectors\WebPos\PullWebPosReceivedEcfsCommand;
use App\Console\Commands\CustomerSuccess\Schedules\CustomerSuccessSchedule;
use App\Console\Commands\Ecosystem\Companies\FlagOverdueCorporateApplicationsCommand;
use App\Console\Commands\Ecosystem\Imports\RunImportSourcesCommand;
use App\Console\Commands\Ecosystem\KanvasAppKeyAlertPendingSourcesCommand;
use App\Console\Commands\Ecosystem\PruneModelCacheTagsCommand;
use App\Console\Commands\Ecosystem\Users\DeleteUsersRequestedCommand;
use App\Console\Commands\Ecosystem\Users\DetectSignupAnomalyCommand;
use App\Console\Commands\Event\GenerateUpcomingTimeSlotsCommand;
use App\Console\Commands\Guild\EscalateOverdueHandoffsCommand;
use App\Console\Commands\Guild\GuildDailyLeadsDigestCommand;
use App\Console\Commands\Guild\Schedules\CampaignSchedule;
use App\Console\Commands\ImportPromptsFromDocsCommand;
use App\Console\Commands\Insurance\SendInsuranceInstallmentRemindersCommand;
use App\Console\Commands\Insurance\SendInsurancePolicyRemindersCommand;
use App\Console\Commands\Intelligence\Agents\PruneAgentMemoryCommand;
use App\Console\Commands\Lead\Schedules\LeadFollowUpSchedule;
use App\Console\Commands\NervousSystem\Agents\Coding\ReapCodingAgentRuntimeCommand;
use App\Console\Commands\NervousSystem\Agents\Coding\SweepCodingSessionsCommand;
use App\Console\Commands\NervousSystem\Mcp\RefreshMcpToolCacheCommand;
use App\Console\Commands\NervousSystem\Schedules\NervousSystemSchedule;
use App\Console\Commands\Scribe\Schedules\ScribeSchedule;
use App\Console\Commands\Search\ScoutMessageReindexCommand;
use App\Console\Commands\Social\SocialUserCounterResetCommand;
use App\Console\Commands\Souk\AlertUnverifiedDeliveryOrdersCommand;
use App\Console\Commands\Souk\CancelStalePaymentsCommand;
use App\Console\Commands\Souk\CheckoutReconcileCommand;
use App\Console\Commands\Souk\CheckShippingTierMarginsCommand;
use App\Console\Commands\Souk\OrderFinishExpiredCommand;
use App\Console\Commands\Workflow\PruneIntegrationHistoryCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Kanvas\Apps\Models\AdminActionLog;
use Kanvas\Apps\Models\AppKeyOperation;
use Kanvas\Apps\Models\AppKeySource;
use Kanvas\Workflow\Models\StoredWorkflow;
use Override;
use Spatie\Health\Commands\DispatchQueueCheckJobsCommand;
use Spatie\Health\Commands\RunHealthChecksCommand;
use Spatie\Health\Commands\ScheduleCheckHeartbeatCommand;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @return void
     */
    // Domain-grouped schedules live in App\Console\Schedules\* — extract the
    // next domain into its own class as soon as its entries hit 3+ here, so
    // this method stays a thin dispatcher rather than a god-list.
    #[Override]
    protected function schedule(Schedule $schedule)
    {
        // Safety net so a task added without ->onOneServer() can't run once per scheduler host.
        Schedule::alwaysOnOneServer();

        // Platform health (Spatie).
        $schedule->command(RunHealthChecksCommand::class)->everyMinute();
        $schedule->command(DispatchQueueCheckJobsCommand::class)->everyMinute();
        #$schedule->command(ScheduleCheckHeartbeatCommand::class)->everyMinute();

        // Ecosystem / Social / Souk / Connectors — small enough to inline today.
        $schedule->command(DeleteUsersRequestedCommand::class)->dailyAt('00:00');
        // Honours `workflows.prune_age`; chunked, so the first pass over the backlog is long but
        // never one statement.
        $schedule->command('model:prune', ['--model' => [StoredWorkflow::class]])->dailyAt('03:30')
            ->withoutOverlapping(1380)->onOneServer();
        // Every workflow run that fails or is skipped leaves a history row; without this the table only
        // grows. Time-boxed per run, so it finishes before the business day and never overlaps.
        $schedule->command(PruneIntegrationHistoryCommand::class)->dailyAt('04:00')
            ->withoutOverlapping(60)->onOneServer();
        $schedule->command('model:prune', [
            '--model' => [AppKeySource::class, AdminActionLog::class, AppKeyOperation::class],
        ])->dailyAt('03:45')->withoutOverlapping(120)->onOneServer();
        $schedule->command(KanvasAppKeyAlertPendingSourcesCommand::class)->everyTenMinutes()
            ->withoutOverlapping(20)->onOneServer();
        $schedule->command(DetectSignupAnomalyCommand::class)->hourly()->withoutOverlapping(120)->onOneServer();
        $schedule->command(AlertUnverifiedDeliveryOrdersCommand::class)->hourly()->withoutOverlapping(120)->onOneServer();
        $schedule->command(PollDhlTrackingCommand::class)->hourly()->withoutOverlapping(120)->onOneServer();
        $schedule->command(CheckShippingTierMarginsCommand::class)->dailyAt('07:00')->withoutOverlapping(720)
            ->onOneServer();
        $schedule->command(ReconcileHubSpotCommand::class)->hourly()->withoutOverlapping(120)->onOneServer();
        $schedule->command(CheckSessionHealthCommand::class)->everyThirtyMinutes()->withoutOverlapping(30)->onOneServer()
            ->runInBackground();
        $schedule->command(ReconcileVinSolutionAppointmentsCommand::class)->hourly()->withoutOverlapping(60)->onOneServer()
            ->runInBackground();
        $schedule->command(ExpireApprovalRequestsCommand::class)->hourly()->withoutOverlapping(120)->onOneServer();
        $schedule->command(FlagOverdueCorporateApplicationsCommand::class)->hourly()->withoutOverlapping(120)->onOneServer();
        // Hourly matches the descriptor cache's soft TTL, so a company's first turn of the day is warm
        // rather than paying three round trips per connected MCP server.
        $schedule->command(RefreshMcpToolCacheCommand::class)->hourly()->withoutOverlapping(120)->onOneServer();
        // Coding runtime, two cadences on purpose. A session whose runtime died stays "running"
        // forever and holds a tenant's concurrency slot, so that is checked often; reclaiming disk is
        // housekeeping, and at five minutes it would re-issue a couple of hundred `rm -rf` over SSH
        // for things already gone. Without the second one, workspaces accumulate until the machine's
        // disk fills — which shows up as unrelated services failing on a shared box.
        $schedule->command(SweepCodingSessionsCommand::class)->everyFiveMinutes()
            ->withoutOverlapping(15)->onOneServer();
        $schedule->command(ReapCodingAgentRuntimeCommand::class)->everyTwoHours()
            ->withoutOverlapping(240)->onOneServer();

        // The model cache's tag index never reclaims the entries of keys it has already flushed, and a
        // flush costs a DEL plus a ZREM per entry — so every write to a cached model gets slower as the
        // index grows. Laravel's own cache:prune-stale-tags cannot see them: they are written with no
        // TTL, and it prunes by score.
        $schedule->command(PruneModelCacheTagsCommand::class)->hourly()->withoutOverlapping(120)->onOneServer();
        $schedule->command(SocialUserCounterResetCommand::class, ['13'])->dailyAt('00:00');
        $schedule->command(OrderFinishExpiredCommand::class)->everyMinute();
        $schedule->command(CheckExpiringOrdersCommand::class)->everyMinute();
        $schedule->command(ChargeLateOrdersCommand::class)->hourly()->withoutOverlapping(120);
        $schedule->command(ExpireUnusedParkingVisitsCommand::class)->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();
        $schedule->command(CancelStalePaymentsCommand::class)->everyFiveMinutes();
        $schedule->command(CheckoutReconcileCommand::class)->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();

        // Event — roll the booking window forward daily so active schedule rules always
        // have slots up to their app's horizon, and refresh price snapshots on unsold ones.
        $schedule->command(GenerateUpcomingTimeSlotsCommand::class, ['--prune'])->dailyAt('01:30')->withoutOverlapping(720);

        // Guild daily lead summaries are opt-in per active app/company pair.
        $schedule->command(GuildDailyLeadsDigestCommand::class)->dailyAt('08:00')->withoutOverlapping(720)->onOneServer();
        $schedule->command(PruneAgentMemoryCommand::class)->dailyAt('03:30')->withoutOverlapping(720)->onOneServer();

        $schedule->command(SendInsurancePolicyRemindersCommand::class)->dailyAt('09:00')->withoutOverlapping(720)->onOneServer();
        $schedule->command(SendInsuranceInstallmentRemindersCommand::class)->dailyAt('09:05')->withoutOverlapping(720)->onOneServer();

        // Scheduled imports (FTP/SFTP → mapper → importer). Each source has its own cron + timezone;
        // this tick only queues the ones that are due.
        $schedule->command(RunImportSourcesCommand::class)->everyFifteenMinutes()->withoutOverlapping(30)->onOneServer();

        // Acumatica — incremental delta sync for every opted-in company (gated per company).
        //$schedule->command(ScheduledAcumaticaSyncCommand::class)->hourly()->withoutOverlapping()->onOneServer();

        // Mercury — webhooks carry the live feed; this is the recovery pull. Mercury has no replay API, so an
        // event dropped past its ~1-day retry window is gone unless we go looking. Nightly, off-peak, with a
        // 7-day lookback that comfortably outruns that window.
        $schedule->command(PullMercuryCommand::class, ['--with-ar'])->dailyAt('02:00')->withoutOverlapping()->onOneServer();

        // Brex — no transaction webhook is wired, so this pull is the whole feed (cash + card), not a recovery sweep.
        $schedule->command(PullBrexCommand::class)->dailyAt('02:30')->withoutOverlapping()->onOneServer();

        // WebPOS — vendors' e-CFs into draft bills for the AP agent. Gated per company on scribe-ecf-provider=webpos.
        $schedule->command(PullWebPosReceivedEcfsCommand::class)->hourly()->withoutOverlapping()->onOneServer();

        // Nervous System — agent lifecycle, ledger maintenance, pulse + dashboard
        // rollups, plan + capability sweeps, the daily-learning loop.
        NervousSystemSchedule::register($schedule);

        // Lead follow-up v2 — hourly fan-out + daily summary. Timing map +
        // rationale live in LeadFollowUpSchedule.
        LeadFollowUpSchedule::register($schedule);

        // Handoffs still open past their time: alert their managers, once each.
        $schedule->command(EscalateOverdueHandoffsCommand::class)->everyFiveMinutes()->withoutOverlapping(10)->onOneServer()->runInBackground();

        // Each job decides in the dealer's own time whether conversations are reviewed.
        $schedule->command(DispatchSupervisorReviewsCommand::class)->hourly()->withoutOverlapping(10)->onOneServer()->runInBackground();
        $schedule->command(SendSupervisorDigestCommand::class)->dailyAt('12:00')->withoutOverlapping(60)->onOneServer()->runInBackground();

        // Scribe — daily AR-aging fan-out (per (app, company) tuple with open AR).
        ScribeSchedule::register($schedule);

        // Customer Success — monthly product-update drafts for every account tagged "newsletter".
        // Posts approval cards only; a human still sends.
        CustomerSuccessSchedule::register($schedule);

        // Analytics — weekly Engage usage leaderboard to each company's managers.
        AnalyticsSchedule::register($schedule);

        // BrushCrazy — 15-minute incremental pull behind the mirror webhooks, per mirrored studio.
        BrushCrazySchedule::register($schedule);

        // Communication — the setup/cleanup sweep for messaging connections.
        CommunicationSchedule::register($schedule);

        CampaignSchedule::register($schedule);

        /*         $schedule->command(CollectAgentTelemetryCommand::class)
                    ->everyMinute()
                    ->withoutOverlapping(5)
                    ->runInBackground(); */
        //$schedule->command(SendBookingRemindersCommand::class)->everyFiveMinutes();
        #$schedule->command(ScoutMessageReindexCommand::class, [env('MESSAGE_REINDEX_SCOUT_APP_ID', '13'), env('MESSAGE_REINDEX_SCOUT_MESSAGE_TYPES_ID', '572')])->everyTenMinutes();
        #$schedule->command(MailunregisteredUsersCampaignCommand::class)->weeklyOn(2, '2:30'); //@todo move this to normal cron
        #$schedule->command(ImportPromptsFromDocsCommand::class)->weeklyOn(1, '00:00');

        /**
         * @todo move this to a cron subSystem
         */
        /*        if (getenv('CADDIE_APP_KEY')) {
                   $schedule->command(MailCaddieLabCommand::class, [getenv('CADDIE_APP_KEY')])
                       ->dailyAt('13:00')
                       ->timezone('America/New_York');
               } */
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    #[Override]
    protected function commands()
    {
        $this->load(__DIR__ . '/Commands');

        require base_path('routes/console.php');
    }
}
