<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\Dhl;

use App\Console\Commands\Connectors\PollShippingTrackingCommand;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Dhl\Actions\SyncDhlTrackingAction;
use Kanvas\Workflow\Enums\IntegrationsEnum;

class PollDhlTrackingCommand extends PollShippingTrackingCommand
{
    protected $signature = 'kanvas:dhl-poll-tracking';

    protected $description = 'Poll DHL tracking for dispatched DHL orders, move them to delivered or returned and store the proof of delivery';

    protected function integration(): IntegrationsEnum
    {
        return IntegrationsEnum::DHL;
    }

    protected function sync(Apps $app, Companies $company): array
    {
        return new SyncDhlTrackingAction($app, $company)->execute();
    }
}
