<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\Connectors\VinSolution\Actions\PullLeadAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Users\Models\Users;

/**
 * The extension pulls a lead it created from the page, unless the rep left first. Then this does, so the
 * lead still gets its vehicle and is announced.
 */
class PullLeadCreatedFromPageJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    /** Long enough for the extension's own pull to finish. */
    private const int DELAY_MINUTES = 2;

    private const int RETRY_SECONDS = 300;

    public int $tries = 3;
    public int $backoff = self::RETRY_SECONDS;
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Lead $lead,
        public readonly Users $user,
    ) {
        $this->delay(now()->addMinutes(self::DELAY_MINUTES));
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->lead->app);

        if (! $this->lead->get(LeadCustomFieldEnum::ANNOUNCE_ON_PULL->value)) {
            return;
        }

        new PullLeadAction($this->lead->app, $this->lead->company, $this->user)->execute(lead: $this->lead);

        // The pull reports a failed announcement instead of throwing it.
        if ($this->lead->get(LeadCustomFieldEnum::ANNOUNCE_ON_PULL->value)) {
            $this->release(self::RETRY_SECONDS);
        }
    }
}
