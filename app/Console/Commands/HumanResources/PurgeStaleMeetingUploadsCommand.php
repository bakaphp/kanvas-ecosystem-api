<?php

declare(strict_types=1);

namespace App\Console\Commands\HumanResources;

use Illuminate\Console\Command;
use Kanvas\HumanResources\Meetings\Retention\Actions\PurgeStaleMeetingRecordingUploadsAction;

/**
 * Deletes the recording uploads in parts that were started and never completed, with their part
 * files. It sweeps its own table by age and binds no app (there is none in scope: the rows are
 * deleted, nothing app-scoped runs), so it does not call overwriteAppService.
 */
class PurgeStaleMeetingUploadsCommand extends Command
{
    protected $signature = 'kanvas:meeting:purge-stale-uploads
        {--hours= : Delete uploads with nothing arriving for this many hours (default: config meetings.recording_upload.stale_after_hours)}';

    protected $description = 'Delete meeting recording uploads in parts that were never completed.';

    public function handle(): int
    {
        $hours = $this->option('hours');
        $purged = new PurgeStaleMeetingRecordingUploadsAction($hours !== null ? (int) $hours : null)->execute();

        $this->info(sprintf('%d stale meeting recording uploads purged.', $purged));

        return self::SUCCESS;
    }
}
