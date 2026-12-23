<?php

declare(strict_types=1);

namespace App\Console\Commands\Guild;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Campaigns\Actions\ApplyCampaignEventAction;
use Kanvas\Guild\Campaigns\Models\CampaignEvent;
use Throwable;

class ApplyPendingCampaignEventsCommand extends Command
{
    use KanvasJobsTrait;

    private const int MAX_ATTEMPTS = 10;

    protected $signature = 'kanvas:campaigns-apply-pending-events {--minutes=15}';

    protected $description = 'Run the effects of provider events that were recorded but never applied';

    public function handle(): int
    {
        $applied = 0;
        $failed = 0;
        $cutoff = Carbon::now()->subMinutes((int) $this->option('minutes'));

        $pending = CampaignEvent::query()
            ->pending()
            ->where(function (Builder $query): void {
                $query
                    ->where('attempts', '<', self::MAX_ATTEMPTS)
                    ->orWhere('updated_at', '<=', Carbon::now()->subDay());
            })
            ->where('updated_at', '<=', $cutoff);

        foreach ($pending->lazyById() as $event) {
            $app = Apps::query()->find($event->apps_id);

            if ($app === null) {
                continue;
            }

            $this->overwriteAppService($app);

            try {
                new ApplyCampaignEventAction($event)->execute();
                $applied++;
            } catch (Throwable $exception) {
                if ($event->refresh()->attempts >= self::MAX_ATTEMPTS) {
                    report($exception);
                }

                $failed++;
            }
        }

        $this->info('Campaign events applied: ' . $applied . ', failed: ' . $failed);

        return self::SUCCESS;
    }
}
