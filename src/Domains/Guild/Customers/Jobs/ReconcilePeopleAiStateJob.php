<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Context;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Guild\Leads\Services\CrmLeadSourceSynchronizer;

/**
 * Asks the CRM whether a person's current lead is still open. A close it reports reaches the person
 * through the lead's own update, like any other close; no answer changes nothing. Unique until it
 * starts, so a burst of inquiries is one check and an inquiry arriving mid-check queues the next.
 */
final class ReconcilePeopleAiStateJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public const string RECONCILING = 'people_ai_state_reconciling';

    public int $tries = 3;

    // A check that never ran (a lost job) must not block the person's next one forever.
    public int $uniqueFor = 900;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public readonly People $people)
    {
    }

    public function uniqueId(): string
    {
        return $this->people->apps_id . ':' . $this->people->getId();
    }

    public function handle(CrmLeadSourceSynchronizer $synchronizer): void
    {
        $this->overwriteAppService($this->people->app);

        $state = $this->people->aiState();
        $lead = $state !== null ? LeadsRepository::getPeopleAiStateLead($this->people, $state) : null;

        if ($lead === null || ! $synchronizer->canSync($lead)) {
            return;
        }

        Context::addHidden(self::RECONCILING, true);

        try {
            $synchronizer->sync($lead);
        } finally {
            Context::forgetHidden(self::RECONCILING);
        }
    }
}
