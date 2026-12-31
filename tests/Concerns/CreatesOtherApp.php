<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Baka\Traits\KanvasJobsTrait;
use Kanvas\Apps\Actions\CreateAppsAction;
use Kanvas\Apps\DataTransferObject\AppInput;
use Kanvas\Apps\Models\Apps;

trait CreatesOtherApp
{
    use KanvasJobsTrait;

    /**
     * Creating an app leaves it, and its permission scope, as the current one; the test, and its
     * tearDown, still run as the app they started on.
     */
    protected function otherApp(): Apps
    {
        $app = app(Apps::class);

        try {
            return new CreateAppsAction(
                AppInput::from([
                    'url' => 'other-app.test',
                    'is_actived' => '1',
                    'ecosystem_auth' => '1',
                    'payments_active' => '1',
                    'is_public' => '1',
                    'domain_based' => '1',
                    'name' => 'Other app ' . uniqid(),
                    'description' => 'Second app for another tenant',
                    'domain' => 'other-app.test',
                ]),
                auth()->user()
            )->execute();
        } finally {
            $this->overwriteAppService($app);
        }
    }
}
