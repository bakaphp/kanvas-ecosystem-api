<?php

declare(strict_types=1);

namespace App\Console\Commands\Event;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Event\Programs\Models\Program;
use Kanvas\Event\Programs\Services\ProgramProgressService;

class RebuildProgramProgressCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:events:rebuild-program-progress
                            {app_id : The application ID}
                            {--company= : Only this company; every company with a program when omitted}';

    protected $description = "Recompute every person's progress in an app's event programs from their registrations";

    public function handle(): int
    {
        /** @var Apps $app */
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);

        $companyIds = $this->option('company') !== null
            ? [(int) $this->option('company')]
            : Program::query()
                ->fromApp($app)
                ->distinct()
                ->pluck('companies_id')
                ->all();

        $service = new ProgramProgressService();

        foreach ($companyIds as $companyId) {
            $company = Companies::getById((int) $companyId);
            $changed = $service->rebuildCompany($app, $company);

            $this->info("{$company->name}: {$changed} progress rows changed");
        }

        return self::SUCCESS;
    }
}
