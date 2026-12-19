<?php

declare(strict_types=1);

namespace App\Console\Commands\Insurance\Concerns;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Insurance\Enums\InsuranceOrderTypeEnum;
use Kanvas\Souk\Orders\Models\OrderTypes;
use Throwable;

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

        // A deleted app can still own an insurance order type; one app must never stop the run for the rest.
        $apps = Apps::query()
            ->whereIn('id', $appIds)
            ->notDeleted()
            ->get();

        foreach ($apps as $app) {
            $this->overwriteAppService($app);

            $today = $this->option('date')
                ? Carbon::parse($this->option('date'))->startOfDay()
                : Carbon::now($app->get('timezone') ?: null)->startOfDay();

            try {
                $run($app, $today);
            } catch (Throwable $exception) {
                report($exception);
                $this->error('App ' . $app->getId() . ': ' . $exception->getMessage());
            }
        }
    }
}
