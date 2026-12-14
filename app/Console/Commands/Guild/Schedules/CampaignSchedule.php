<?php

declare(strict_types=1);

namespace App\Console\Commands\Guild\Schedules;

use App\Console\Commands\Guild\ApplyPendingCampaignEventsCommand;
use App\Console\Commands\Guild\PruneCampaignEventsCommand;
use App\Console\Commands\Guild\PruneCampaignRecipientsCommand;
use App\Console\Commands\Guild\RedispatchStuckCampaignsCommand;
use App\Console\Commands\Guild\SweepCampaignLeasesCommand;
use Illuminate\Console\Scheduling\Schedule;

final class CampaignSchedule
{
    public static function register(Schedule $schedule): void
    {
        $schedule->command(SweepCampaignLeasesCommand::class)
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer();

        $schedule->command(RedispatchStuckCampaignsCommand::class)
            ->everyTenMinutes()
            ->withoutOverlapping(10)
            ->onOneServer();

        $schedule->command(ApplyPendingCampaignEventsCommand::class)
            ->everyTenMinutes()
            ->withoutOverlapping(10)
            ->onOneServer();

        $schedule->command(PruneCampaignEventsCommand::class)
            ->dailyAt('04:00')
            ->withoutOverlapping(120)
            ->onOneServer();

        $schedule->command(PruneCampaignRecipientsCommand::class)
            ->dailyAt('03:30')
            ->withoutOverlapping(120)
            ->onOneServer();
    }
}
