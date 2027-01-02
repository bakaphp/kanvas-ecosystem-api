<?php

declare(strict_types=1);

namespace Tests\Connectors\Traits;

use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Override;

trait PausesVinSolutionApi
{
    /**
     * The current app as the code sees it during a pause. The setting is not saved: tests running in
     * parallel share the app.
     */
    protected function appWithVinSolutionPaused(string $reconnectedDealers = ''): Apps
    {
        $app = new class () extends Apps {
            protected $table = 'apps';
            public string $reconnectedDealers = '';

            #[Override]
            public function get(string $key, mixed $defaultValue = null): mixed
            {
                return match ($key) {
                    ConfigurationEnum::API_PAUSED->value => '1',
                    ConfigurationEnum::API_RECONNECTED_DEALERS->value => $this->reconnectedDealers,
                    default => parent::get($key, $defaultValue),
                };
            }
        };
        $app->setRawAttributes(app(Apps::class)->getAttributes(), true);
        $app->exists = true;
        $app->reconnectedDealers = $reconnectedDealers;

        return $app;
    }
}
