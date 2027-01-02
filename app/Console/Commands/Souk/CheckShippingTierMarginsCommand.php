<?php

declare(strict_types=1);

namespace App\Console\Commands\Souk;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Souk\Shipping\Tiers\Actions\CheckShippingTierOfferMarginAction;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;
use Throwable;

class CheckShippingTierMarginsCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:souk-check-shipping-tier-margins {app_id?}';

    protected $description = 'Quote each shipping tier offer with a minimum margin and alert the owner when it drops below it';

    public function handle(): int
    {
        $appIds = $this->argument('app_id') !== null
            ? [(int) $this->argument('app_id')]
            : ShippingTierOffer::query()->notDeleted()->whereNotNull('min_margin')->distinct()->pluck('apps_id');

        foreach ($appIds as $appId) {
            $app = Apps::getById((int) $appId);
            $this->overwriteAppService($app);
            $this->checkApp($app);
        }

        return self::SUCCESS;
    }

    private function checkApp(Apps $app): void
    {
        $offers = ShippingTierOffer::query()
            ->fromApp($app->getId())
            ->notDeleted()
            ->whereNotNull('min_margin')
            ->whereHas('tier', fn ($query) => $query->notDeleted()->where('is_active', 1))
            ->with(['tier', 'destinations', 'prices', 'company'])
            ->lazyById();

        $alerted = 0;
        $unread = 0;

        foreach ($offers as $offer) {
            try {
                $raised = new CheckShippingTierOfferMarginAction($offer)->execute();
                $alerted += (int) $raised;
                $unread += (int) ($raised === null);
            } catch (Throwable $exception) {
                report($exception);
                $unread++;
            }
        }

        $this->info("App {$app->getId()}: {$alerted} offer(s) alerted, {$unread} without a quote");
    }
}
