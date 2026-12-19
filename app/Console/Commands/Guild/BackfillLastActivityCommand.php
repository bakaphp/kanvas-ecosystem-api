<?php

declare(strict_types=1);

namespace App\Console\Commands\Guild;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Guild\Listeners\RecordLastActivityListener;
use Kanvas\Social\Messages\Models\AppModuleMessage;
use Kanvas\SystemModules\Models\SystemModules;

/**
 * Fills `last_activity_at` from the messages already attached to each record. Resumable and safe to
 * run beside live traffic: the write only ever moves the column forward, so a rerun or a note landing
 * mid-run changes nothing it shouldn't. Runs over rows, not apps, so no app scope is bound.
 */
class BackfillLastActivityCommand extends Command
{
    protected $signature = 'guild:backfill-last-activity
                            {--app= : Only this app id}
                            {--type= : Only one table: Lead, Deal, People or Organization}
                            {--from-id=0 : Resume from this record id (use with --type)}
                            {--chunk=1000 : Records per chunk}';

    protected $description = 'Fill leads/deals/peoples/organizations.last_activity_at from their attached messages';

    public function handle(): int
    {
        $appId = $this->option('app') !== null ? (int) $this->option('app') : null;
        $fromId = (int) $this->option('from-id');
        $chunk = max(1, (int) $this->option('chunk'));

        $type = $this->option('type');
        $classes = array_filter(
            RecordLastActivityListener::TRACKED,
            fn (string $class): bool => $type === null || class_basename($class) === $type,
        );

        if ($classes === []) {
            $this->error('--type must be one of: Lead, Deal, People, Organization');

            return self::FAILURE;
        }

        foreach ($classes as $class) {
            $stamped = 0;
            $modules = array_values(array_unique([$class, SystemModules::getLegacyNamespace($class)]));

            $class::query()
                ->toBase()
                ->select(['id', 'apps_id'])
                ->where('is_deleted', 0)
                ->where('id', '>', $fromId)
                ->when($appId !== null, fn ($q) => $q->where('apps_id', $appId))
                ->chunkById($chunk, function (Collection $rows) use ($class, $modules, &$stamped): void {
                    foreach ($rows->groupBy('apps_id') as $appsId => $records) {
                        $latest = AppModuleMessage::query()
                            ->toBase()
                            ->where('apps_id', $appsId)
                            ->whereIn('system_modules', $modules)
                            ->whereIn('entity_id', $records->pluck('id'))
                            ->where('is_deleted', 0)
                            ->groupBy('entity_id')
                            ->selectRaw('entity_id, MAX(created_at) AS latest')
                            ->pluck('latest', 'entity_id');

                        foreach ($latest as $entityId => $at) {
                            $class::recordActivity((int) $entityId, (int) $appsId, Carbon::parse($at));
                            $stamped++;
                        }
                    }

                    $this->output->write('.');
                });

            $this->newLine();
            $this->info(sprintf('%s: %d records with activity', class_basename($class), $stamped));
        }

        return self::SUCCESS;
    }
}
