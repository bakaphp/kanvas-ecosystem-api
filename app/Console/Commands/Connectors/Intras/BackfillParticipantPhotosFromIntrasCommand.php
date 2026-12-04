<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\Intras;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Intras\Actions\BackfillParticipantPhotosFromIntrasAction;

class BackfillParticipantPhotosFromIntrasCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:intras-backfill-participant-photos
                            {app_id : The Intras app}
                            {company_id : Company whose people to update}
                            {--limit= : Stop after this many already-imported people}
                            {--dry-run : Count the photos found and link nothing}';

    protected $description = 'Link SIPGO participant photos onto People already imported from Intras';

    public function handle(): int
    {
        /** @var Apps $app */
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);

        $company = Companies::getById((int) $this->argument('company_id'));
        $limit = $this->option('limit') !== null ? (int) $this->option('limit') : null;

        $result = new BackfillParticipantPhotosFromIntrasAction(
            app: $app,
            company: $company,
            limit: $limit,
            dryRun: (bool) $this->option('dry-run'),
            onProgress: fn (array $progress) => $this->line(sprintf(
                '  scanned: %d  with photo: %d  linked: %d',
                $progress['scanned'],
                $progress['with_photo'],
                $progress['linked'],
            )),
        )->execute();

        $this->info(sprintf(
            'Done. Scanned: %d  With photo in SIPGO: %d  Linked: %d',
            $result['scanned'],
            $result['with_photo'],
            $result['linked'],
        ));

        return self::SUCCESS;
    }
}
