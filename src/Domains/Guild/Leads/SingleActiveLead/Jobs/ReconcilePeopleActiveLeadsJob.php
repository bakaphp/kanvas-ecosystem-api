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
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\SingleActiveLead\Actions\SyncPeopleLeadSettingsAction;
use Kanvas\Guild\Leads\SingleActiveLead\Enums\LeadContextEnum;
use Kanvas\Guild\Leads\SingleActiveLead\Services\CurrentLeadResolver;
use Kanvas\Guild\Leads\SingleActiveLead\Services\LeadStatusSources;
use Kanvas\Guild\Leads\SingleActiveLead\SingleActiveLead;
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

        if (! SingleActiveLead::isEnabledFor($this->people)) {
            return;
        }

        $current = new CurrentLeadResolver()->resolve($this->people);
        $leads = $current->held->all();
        if ($current->context === LeadContextEnum::OPEN) {
            $leads[] = $current->lead;
        }

        $failure = null;
        foreach ($leads as $lead) {
            try {
                LeadStatusSources::for($lead)?->refresh($lead);
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }

        $updated = new SyncPeopleLeadSettingsAction($this->people->refresh())->execute();

        // One lead the CRM could not answer for does not stop the others, but the job is retried: the
        // held lead is already announced, so nothing else would ask the CRM again.
        if ($failure !== null) {
            throw $failure;
        }

        // A successful pull can precede the CRM's final decision. The stamp prevents a second dispatch.
        if ($this->attempts() < $this->tries && $updated?->held->contains(
            fn (Lead $lead): bool => LeadStatusSources::for($lead) !== null
        )) {
            $this->release($this->backoff);
        }
    }
}
