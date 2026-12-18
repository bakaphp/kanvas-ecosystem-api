<?php

declare(strict_types=1);

namespace App\Console\Commands\Insurance\Concerns;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Insurance\Enums\InsuranceOrderTypeEnum;
use Kanvas\Souk\Orders\Models\OrderTypes;

trait RunsPerInsuranceApp
{
    use KanvasJobsTrait;

    private function forEachInsuranceApp(callable $run): void
    {
        $appIds = OrderTypes::query()
            ->where('name', InsuranceOrderTypeEnum::INSURANCE->value)
            ->when($this->option('app'), fn ($query, $appId) => $query->where('apps_id', (int) $appId))
            ->pluck('apps_id')
            ->unique();

        foreach ($appIds as $appId) {
            $app = Apps::getById((int) $appId);
            $this->overwriteAppService($app);

            $today = $this->option('date')
                ? Carbon::parse($this->option('date'))->startOfDay()
                : Carbon::now($app->get('timezone') ?: null)->startOfDay();

            $run($app, $today);
        }
    }
}
