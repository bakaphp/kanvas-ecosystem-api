<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\Domex;

use App\Console\Commands\Connectors\PollShippingTrackingCommand;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Domex\Actions\SyncDomexTrackingAction;
use Kanvas\Workflow\Enums\IntegrationsEnum;

class PollDomexTrackingCommand extends PollShippingTrackingCommand
{
    protected $signature = 'kanvas:domex-poll-tracking';

    protected $description = 'Poll Domex package status for dispatched Domex orders and move them to delivered or returned';

    protected function integration(): IntegrationsEnum
    {
        return IntegrationsEnum::DOMEX;
    }

    protected function sync(Apps $app, Companies $company): array
    {
        return new SyncDomexTrackingAction($app, $company)->execute();
    }
}
