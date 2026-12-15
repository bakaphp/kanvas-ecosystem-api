<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\SingleActiveLead\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Guild\Leads\SingleActiveLead\Actions\SyncPeopleLeadSettingsAction;
use Kanvas\Guild\Leads\SingleActiveLead\Services\LeadStatusSources;
use Throwable;

/**
 * A CRM sends the second lead first and settles the statuses afterwards, often without a webhook
 * Kanvas hears. Asking it again for each of the person's open leads lets the CRM's answer land,
 * and the sync that follows moves the settings if the current lead closed.
 */
final class ReconcilePeopleActiveLeadsJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;
    public int $backoff = 120;
    public int $uniqueFor = 300;
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Apps $app,
        public readonly People $people,
    ) {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->people->getId();
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        $failure = null;

        foreach (LeadsRepository::getPeopleOpenLeads($this->people)->get() as $lead) {
            try {
                LeadStatusSources::for($lead)?->refresh($lead);
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }

        new SyncPeopleLeadSettingsAction($this->people->refresh())->execute();

        // One lead the CRM could not answer for does not stop the others, but the job is retried: the
        // held lead is already announced, so nothing else would ask the CRM again.
        if ($failure !== null) {
            throw $failure;
        }
    }
}
