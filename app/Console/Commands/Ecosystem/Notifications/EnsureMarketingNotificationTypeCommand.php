<?php

declare(strict_types=1);

namespace App\Console\Commands\Ecosystem\Notifications;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Notifications\Actions\EnsureMarketingNotificationTypeAction;

class EnsureMarketingNotificationTypeCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:ensure-marketing-notification-type {--app_id=}';

    protected $description = 'Create the marketing notification type for one app or for every app';

    public function handle(): int
    {
        $apps = $this->option('app_id') !== null
            ? Apps::query()->where('id', (int) $this->option('app_id'))->get()
            : Apps::query()->get();

        foreach ($apps as $app) {
            $this->overwriteAppService($app);

            new EnsureMarketingNotificationTypeAction($app)->execute();
            $this->line('marketing type ready for app ' . $app->getId());
        }

        return self::SUCCESS;
    }
}
