<?php

declare(strict_types=1);

namespace App\Console\Commands\Insurance;

use App\Console\Commands\Insurance\Concerns\RunsPerInsuranceApp;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Insurance\Actions\SendInsurancePolicyRemindersAction;

class SendInsurancePolicyRemindersCommand extends Command
{
    use RunsPerInsuranceApp;

    protected $signature = 'kanvas:insurance-send-policy-reminders {--app= : Restrict to one app id} {--date= : Simulate today (YYYY-MM-DD)}';

    protected $description = 'Remind users before their insurance policy expires (idempotent per policy end date and day offset)';

    public function handle(): int
    {
        $this->forEachInsuranceApp(function (Apps $app, Carbon $today): void {
            $sent = new SendInsurancePolicyRemindersAction($app, $today)->execute();

            $this->info('App ' . $app->getId() . ': ' . $sent . ' policy reminders sent for ' . $today->toDateString());
        });

        return self::SUCCESS;
    }
}
