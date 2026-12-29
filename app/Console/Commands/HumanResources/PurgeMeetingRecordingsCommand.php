<?php

declare(strict_types=1);

namespace App\Console\Commands\HumanResources;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Retention\Actions\PurgeExpiredMeetingRecordingsAction;

/**
 * Daily: deletes the audio of meetings older than their company's `meeting_recording_retention_days`
 * and stamps `purged_at`. Transcripts and notes stay. A company that set nothing keeps its audio.
 */
class PurgeMeetingRecordingsCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:meeting:purge-recordings';

    protected $description = 'Delete meeting audio older than each company\'s retention setting.';

    public function handle(): int
    {
        // Only the (app, company) pairs that still hold audio are worth a settings read.
        $pairs = Meeting::query()
            ->whereHas('recording', fn (Builder $recording) => $recording->whereNull('purged_at'))
            ->select(['apps_id', 'companies_id'])
            ->distinct()
            ->toBase()
            ->get()
            ->groupBy('apps_id');

        $purged = 0;

        foreach ($pairs as $appId => $rows) {
            $app = Apps::query()->find((int) $appId);

            if ($app === null) {
                continue;
            }

            $this->overwriteAppService($app);

            foreach ($rows as $row) {
                $company = Companies::query()->find((int) $row->companies_id);

                if ($company === null) {
                    continue;
                }

                $count = new PurgeExpiredMeetingRecordingsAction($app, $company)->execute();
                $purged += $count;

                if ($count > 0) {
                    $this->line(sprintf('App %d, company %d: %d recordings purged.', $app->getId(), $company->getId(), $count));
                }
            }
        }

        $this->info(sprintf('%d meeting recordings purged.', $purged));

        return self::SUCCESS;
    }
}
