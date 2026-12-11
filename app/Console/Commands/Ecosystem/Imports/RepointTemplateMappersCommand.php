<?php

declare(strict_types=1);

namespace App\Console\Commands\Ecosystem\Imports;

use Illuminate\Console\Command;
use Kanvas\Imports\Actions\RepointTemplateMappersAction;

/**
 * A row backfill across every app with no app in scope, so there is no app service to rebind.
 */
class RepointTemplateMappersCommand extends Command
{
    protected $signature = 'kanvas:imports:repoint-template-mappers
                            {--apply : Write the change; without it the command only lists what would move}';

    protected $description = 'Move template-made mappers onto the app-wide importable system module';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $moved = new RepointTemplateMappersAction($apply)->execute();

        if ($moved === []) {
            $this->info('Every template mapper already points at its app-wide module.');

            return self::SUCCESS;
        }

        $this->table(
            ['Mapper', 'App', 'Company', 'Name', 'From module', 'To module'],
            array_map(fn (array $row): array => array_values($row), $moved)
        );
        $this->info(sprintf(
            $apply ? '%d mapper(s) moved.' : '%d mapper(s) would move. Run again with --apply to write.',
            count($moved)
        ));

        return self::SUCCESS;
    }
}
