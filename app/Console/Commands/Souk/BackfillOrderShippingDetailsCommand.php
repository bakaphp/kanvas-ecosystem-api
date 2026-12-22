<?php

declare(strict_types=1);

namespace App\Console\Commands\Souk;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Souk\Shipping\Details\Actions\BackfillOrderShippingDetailsAction;

class BackfillOrderShippingDetailsCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:souk-backfill-order-shipping-details {app_id? : Only this app} {--chunk=500}';

    protected $description = 'Create order_shipping_details rows from metadata.shipping for orders that have none';

    public function handle(): int
    {
        $apps = $this->argument('app_id') === null
            ? Apps::query()->where('is_deleted', 0)->get()
            : Apps::query()->whereKey((int) $this->argument('app_id'))->get();

        foreach ($apps as $app) {
            $this->overwriteAppService($app);

            $recorded = new BackfillOrderShippingDetailsAction($app, (int) $this->option('chunk'))->execute();

            $this->info("App {$app->getId()}: {$recorded} shipping detail rows created");
        }

        return self::SUCCESS;
    }
}
