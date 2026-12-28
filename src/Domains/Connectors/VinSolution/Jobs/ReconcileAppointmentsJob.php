<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Appointments\VinSolutionAppointmentOutcomeProvider;
use Kanvas\Event\Appointments\Actions\ReconcileAppointmentsAction;
use Kanvas\Event\Appointments\Enums\ConfigurationEnum;
use Kanvas\Guild\Appointments\Actions\FollowUpMissedAppointmentsAction;

class ReconcileAppointmentsJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public int $timeout = 1800;
    public int $tries = 1;
    public int $uniqueFor = 3600;

    public function __construct(
        public readonly Apps $app,
        public readonly Companies $company,
    ) {
    }

    public function uniqueId(): string
    {
        return $this->app->getId() . '-' . $this->company->getId();
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        // Turned off after the command queued this run.
        if (! ConfigurationEnum::isEnabled($this->company)) {
            return;
        }

        new ReconcileAppointmentsAction(
            $this->app,
            $this->company,
            new VinSolutionAppointmentOutcomeProvider()
        )->execute();

        new FollowUpMissedAppointmentsAction($this->app, $this->company)->execute();
    }
}
