<?php

declare(strict_types=1);

namespace App\Console\Commands\Analytics\Schedules;

use App\Console\Commands\Analytics\ReportingRebuildCommand;
use App\Console\Commands\Analytics\ReportingReconcileCommand;
use App\Console\Commands\Analytics\SendEngageUsageReportCommand;
use Illuminate\Console\Scheduling\Schedule;
use Kanvas\Analytics\Reporting\LeadActivity\LeadActivityDefinition;

/**
 * Analytics domain cron registry. Wired into Kernel.php::schedule().
 *
 * Timing notes:
 *   Mon 08:00 America/New_York  SendEngageUsageReportCommand
 *     — Monday morning so the report lands on the week's first working day covering the seven
 *       complete days behind it. The command resolves that window per company timezone, so the
 *       NY anchor is only the cron clock, not a tenant decision.
 *     — onOneServer() because the fan-out mails managers; a second worker firing it would
 *       double-send.
 *
 *   Daily 08:00 America/New_York  SendEngageUsageReportCommand --daily
 *     — Previous day only, for tenants with the separate daily flag. Runs on Mondays too: it
 *       reports Sunday, the weekly run reports the week, and a tenant opted into both gets both.
 *
 *   Daily 03:00 UTC  ReportingRebuildCommand
 *     — The reconciliation pass for the flat reporting tables. Incremental refresh cannot tell
 *       "deleted at source" from "not in this batch", so a full rebuild is the only run that
 *       prunes. 03:00 keeps it clear of the business day in every tenant timezone.
 *     — runInBackground() because a full rebuild of a large agency is minutes, not seconds, and
 *       must not hold the scheduler.
 *
 *   Daily 05:00 UTC  ReportingReconcileCommand
 *     — Two hours after the rebuild, so it reports on a table that just finished rather than one
 *       mid-write. A flat table fails by being quietly wrong rather than by raising, so drift is
 *       only visible if something looks for it.
 *
 *   Every 5 minutes  ReportingRebuildCommand --all-apps --model=lead_activity --since=20m
 *     — The Sales AI Performance dashboard's table, for every app with the dashboard on. Each run
 *       re-reads the last 20 minutes, four runs deep, so a slow or skipped run leaves no gap, and
 *       visits only the companies with something in that window.
 *
 *   Daily 04:00 UTC  ReportingRebuildCommand --all-apps --model=lead_activity --since=35d
 *     — What the short window cannot see: an outcome on a send older than three days, the rep an
 *       older message counts for once its person has a newer lead, and whatever an outage longer
 *       than 20 minutes skipped. 35 days covers any month a dashboard range usually asks for.
 */
final class AnalyticsSchedule
{
    public static function register(Schedule $schedule): void
    {
        $schedule->command(SendEngageUsageReportCommand::class)
            ->weeklyOn(1, '08:00')
            ->timezone('America/New_York')
            ->withoutOverlapping()
            ->onOneServer()
            ->runInBackground();

        $schedule->command(SendEngageUsageReportCommand::class, ['--daily'])
            ->dailyAt('08:00')
            ->timezone('America/New_York')
            ->withoutOverlapping()
            ->onOneServer()
            ->runInBackground();

        // App 49 (INTRAS) is the only tenant with reporting definitions today. When the registry
        // moves off its hardcoded map and onto the `integrations` row, this becomes a loop over
        // the apps that have the connector enabled.
        $schedule->command(ReportingRebuildCommand::class, ['49'])
            ->dailyAt('03:00')
            ->withoutOverlapping(720)
            ->onOneServer()
            ->runInBackground();

        $schedule->command(ReportingReconcileCommand::class, ['49'])
            ->dailyAt('05:00')
            ->withoutOverlapping(720)
            ->onOneServer()
            ->runInBackground();

        $leadActivity = '--model=' . LeadActivityDefinition::MODEL;

        $schedule->command(ReportingRebuildCommand::class, ['--all-apps', $leadActivity, '--since=20m'])
            ->everyFiveMinutes()
            ->withoutOverlapping(15)
            ->onOneServer()
            ->runInBackground();

        $schedule->command(ReportingRebuildCommand::class, ['--all-apps', $leadActivity, '--since=35d'])
            ->dailyAt('04:00')
            ->withoutOverlapping(720)
            ->onOneServer()
            ->runInBackground();
    }
}
