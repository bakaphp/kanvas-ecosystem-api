<?php

declare(strict_types=1);

namespace App\Console\Commands\Ecosystem;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Actions\AlertAppKeyExpiringAction;
use Kanvas\Apps\Models\AppKey;

class KanvasAppKeyAlertExpiringCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:app-key-alert-expiring';

    protected $description = 'Email the owner of each app key and the platform team 7 days and 1 day before it expires';

    public function handle(): int
    {
        $sent = 0;

        $keys = AppKey::notDeleted()
            ->whereBetween('expires_at', [
                now()->toDateTimeString(),
                now()->addDays(AlertAppKeyExpiringAction::FIRST_NOTICE_DAYS)->endOfDay()->toDateTimeString(),
            ])
            ->get();

        foreach ($keys as $key) {
            if ($key->app === null || $key->app->is_deleted) {
                continue;
            }

            $this->overwriteAppService($key->app);
            $sent += new AlertAppKeyExpiringAction($key)->execute();
        }

        $this->info("Sent {$sent} app key expiration alerts.");

        return self::SUCCESS;
    }
}
