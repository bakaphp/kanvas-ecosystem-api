<?php

declare(strict_types=1);

namespace App\Console\Commands\Intelligence\Leads;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignDraft;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Leads\DataTransferObject\UnsentFirstMessage;
use Kanvas\Intelligence\Leads\Jobs\SendFirstMessageJob;
use Kanvas\Intelligence\Leads\Services\FirstMessageEligibilityService;
use Kanvas\Intelligence\Leads\Services\UnsentFirstMessageService;

class SendFirstMessageCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:intelligence:send-first-message
                            {app_id : The app}
                            {--lead_ids= : These leads only, e.g. 12,45,88}
                            {--all : Every lead in the report created in the CRM within a day of reaching Kanvas}
                            {--company_id= : Only this dealer}
                            {--days=2 : With --all, how many days back to look}
                            {--limit=50 : The most leads to send to}
                            {--send : Really send; without it, only show who would get one}';

    protected $description = 'Send the first message to leads that never got one';

    public function handle(): int
    {
        $ids = CampaignDraft::ids(explode(',', (string) $this->option('lead_ids')));
        $all = (bool) $this->option('all');

        if ($all === ($ids !== [])) {
            $this->error('Pass either --lead_ids or --all.');

            return self::FAILURE;
        }

        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);
        $company = $this->option('company_id') ? Companies::getById((int) $this->option('company_id')) : null;

        $leads = $all ? $this->unsentLeads($app, $company) : $this->leadsById($app, $ids, $company);
        $missing = array_diff($ids, $leads->pluck('id')->all());
        if ($missing !== []) {
            $this->warn('Not found: ' . implode(', ', $missing));
        }

        $send = (bool) $this->option('send');
        $limit = max(1, (int) $this->option('limit'));
        $eligibility = new FirstMessageEligibilityService($app);
        $rows = [];
        $eligible = 0;

        foreach ($leads as $lead) {
            $blocker = $eligibility->blocker($lead);
            $goes = $blocker === null && $eligible < $limit;

            if ($goes) {
                $eligible++;
                if ($send) {
                    SendFirstMessageJob::dispatch($app, $lead);
                }
            }

            $rows[] = [
                $lead->getId(),
                $lead->people?->name,
                $lead->company->name,
                match (true) {
                    $blocker !== null => 'no: ' . $blocker->value,
                    ! $goes => 'no: over the limit',
                    $send => 'queued',
                    default => 'would send',
                },
            ];
        }

        $this->table(['Lead', 'Name', 'Dealer', 'First message'], $rows);
        $this->info($send
            ? sprintf('%d queued.', $eligible)
            : sprintf('%d would be sent. Nothing was sent: add --send to send.', $eligible));

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, Lead>
     */
    private function unsentLeads(Apps $app, ?Companies $company): Collection
    {
        return new UnsentFirstMessageService($app)
            ->report(max(1, (int) $this->option('days')), $company)
            ->rows()
            ->filter(fn (UnsentFirstMessage $row): bool => $row->isSafeToSendInBulk())
            ->map(fn (UnsentFirstMessage $row): Lead => $row->lead)
            ->values();
    }

    /**
     * @param list<int> $ids
     * @return Collection<int, Lead>
     */
    private function leadsById(Apps $app, array $ids, ?Companies $company): Collection
    {
        return Lead::query()
            ->fromApp($app)
            ->when($company !== null, fn (Builder $query): Builder => $query->fromCompany($company->getId()))
            ->notDeleted()
            ->whereIn('id', $ids)
            ->with(['people', 'company', 'source'])
            ->get()
            ->filter(fn (Lead $lead): bool => $lead->company !== null)
            ->values();
    }
}
