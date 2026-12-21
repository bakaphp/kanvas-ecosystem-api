<?php

declare(strict_types=1);

namespace App\Console\Commands\Guild;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Actions\UpdatePeopleAiStateAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleAiStateService;

/**
 * Run for a company once `guild_people_owned_ai_state` is on for it or its app: every person gets their AI
 * state from their current lead, and a person already enrolled has their current lead re-checked.
 * It writes only with the setting on: a mode a rep picks on a lead while it is off stays on that
 * lead, and a person enrolled before then would never get it.
 */
class EnrollPeopleAiStateCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas-guild:enroll-people-ai-state
                            {apps_id : App the company belongs to}
                            {companies_id : Company to enroll}
                            {--dry-run : Report the counts and the conflicts without writing}';

    protected $description = 'Give every person of a company their own AI Mode and Follow-Up state';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('apps_id'));
        $this->overwriteAppService($app);

        $company = Companies::getById((int) $this->argument('companies_id'));
        $service = new PeopleAiStateService();
        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun && ! $service->isEnabled($app, $company)) {
            $this->error('Turn ' . PeopleAiStateService::FLAG . ' on for the company or its app, or use --dry-run.');

            return self::FAILURE;
        }

        foreach ([PeopleAiStateService::CLOSED_DEFAULTS, PeopleAiStateService::NO_LEAD_DEFAULTS] as $setting) {
            if ($company->get($setting) === null) {
                $this->error('Set the company setting ' . $setting . ' first: without it the default is AI Off.');

                return self::FAILURE;
            }
        }

        $enrolled = 0;
        $rechecked = 0;
        $conflicts = 0;
        $people = People::query()->fromApp($app)->fromCompany($company)->notDeleted();

        foreach ($people->lazyById(200) as $person) {
            $isEnrolled = $service->stored($person) !== null;

            if (! $isEnrolled && $service->hasLegacyConflict($person, $service->resolve($person, previous: null))) {
                $this->warn('Person ' . $person->getId() . ': open leads were set by hand to different AI modes.');
                $conflicts++;

                continue;
            }

            if (! $dryRun) {
                new UpdatePeopleAiStateAction($person)->execute();
            }

            $isEnrolled ? $rechecked++ : $enrolled++;
        }

        $this->info(sprintf(
            '%s %d people, re-checked %d already enrolled. %d left for review.',
            $dryRun ? 'Would enroll' : 'Enrolled',
            $enrolled,
            $rechecked,
            $conflicts,
        ));

        return self::SUCCESS;
    }
}
