<?php

declare(strict_types=1);

namespace App\Console\Commands\Communication\Schedules;

use App\Console\Commands\Communication\CommunicationSetupCommand;
use Illuminate\Console\Scheduling\Schedule;

/**
 * Communication cron registry. Wired into Kernel.php::schedule().
 *
 *   daily 04:00   communication:setup --all-apps
 *                 — the durability sweep: recovers setup a dead worker left half-done, retries
 *                   failed and blocked connections, finishes disconnect cleanup, releases shared
 *                   registrations once their deliveries age out, and reconciles lost outcomes.
 *                   Once a day: it rewrites every app's routes and webhooks at the vendor, so
 *                   it should not do so every few minutes. Anything that cannot wait is run by
 *                   hand with `--app=`.
 */
final class CommunicationSchedule
{
    public static function register(Schedule $schedule): void
    {
        $schedule->command(CommunicationSetupCommand::class, ['--all-apps'])
            ->dailyAt('04:00')
            ->withoutOverlapping(120)
            ->onOneServer();
    }
}
