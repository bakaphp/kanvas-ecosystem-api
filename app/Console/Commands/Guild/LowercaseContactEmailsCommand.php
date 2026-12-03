<?php

declare(strict_types=1);

namespace App\Console\Commands\Guild;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Actions\LowercaseContactEmailsAction;

class LowercaseContactEmailsCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:guild-lowercase-contact-emails
                            {app_id : The application}
                            {--company_id= : Only this company}
                            {--apply : Write the changes; without it, only count them}';

    protected $description = 'Lowercase email contacts stored as typed, removing the ones that become duplicates';

    public function handle(): int
    {
        /** @var Apps $app */
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);

        $company = $this->option('company_id') !== null
            ? Companies::getById((int) $this->option('company_id'))
            : null;
        $apply = (bool) $this->option('apply');

        $result = new LowercaseContactEmailsAction($app, $company, $apply)->execute();

        $this->info(sprintf(
            '%s %d mixed-case email(s): %d lowercased, %d duplicate(s) removed.',
            $apply ? 'Fixed' : 'Found',
            $result['found'],
            $result['lowercased'],
            $result['duplicates_removed'],
        ));

        if (! $apply) {
            $this->warn('Dry run: nothing was written. Run again with --apply.');
        }

        return self::SUCCESS;
    }
}
