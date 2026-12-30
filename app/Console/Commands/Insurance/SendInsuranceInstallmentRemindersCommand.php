<?php

declare(strict_types=1);

namespace App\Console\Commands\Insurance;

use App\Console\Commands\Insurance\Concerns\RunsPerInsuranceApp;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Insurance\Actions\SendInsuranceInstallmentRemindersAction;
use Kanvas\Insurance\Actions\SettleCollectedInsuranceInstallmentsAction;

class SendInsuranceInstallmentRemindersCommand extends Command
{
    use RunsPerInsuranceApp;

    protected $signature = 'kanvas:insurance-send-installment-reminders {--app= : Restrict to one app id} {--date= : Simulate today (YYYY-MM-DD)}';

    protected $description = 'Remind customers of their insurance installments 5 days before, on, and 3 days after the due date (idempotent per installment and offset)';

    public function handle(): int
    {
        $this->forEachInsuranceApp(function (Apps $app, Carbon $today): void {
            $settled = new SettleCollectedInsuranceInstallmentsAction($app)->execute();
            $sent = new SendInsuranceInstallmentRemindersAction($app, $today)->execute();

            $this->info(
                'App ' . $app->getId() . ': ' . $sent . ' installment reminders sent for '
                . $today->toDateString() . ', ' . $settled . ' collected installments settled'
            );
        });

        return self::SUCCESS;
    }
}
