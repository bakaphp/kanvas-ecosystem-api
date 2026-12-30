<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Throwable;

abstract class PollShippingTrackingCommand extends Command
{
    use KanvasJobsTrait;

    abstract protected function integration(): IntegrationsEnum;

    abstract protected function sync(Apps $app, Companies $company): array;

    public function handle(): int
    {
        $connections = IntegrationsCompany::query()
            ->whereHas('integration', fn ($query) => $query->where('name', $this->integration()->value))
            ->where('is_active', 1)
            ->where('is_deleted', 0)
            ->get()
            ->unique(
                fn (IntegrationsCompany $connection): string => $connection->apps_id . ':' . $connection->companies_id
            );

        foreach ($connections as $connection) {
            $app = Apps::getById((int) $connection->apps_id);
            $this->overwriteAppService($app);

            try {
                $summary = $this->sync($app, Companies::getById((int) $connection->companies_id));
                $this->info("App {$app->getId()} company {$connection->companies_id}: " . json_encode($summary));
            } catch (Throwable $exception) {
                report($exception);
                $this->error("App {$app->getId()} company {$connection->companies_id}: {$exception->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
