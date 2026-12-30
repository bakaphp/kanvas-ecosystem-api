<?php

declare(strict_types=1);

namespace App\Console\Commands\Guild;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Leads\Handoffs\Actions\EscalateOverdueHandoffAction;
use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Throwable;

/**
 * Nothing happens on a handoff when its time simply passes, so this is what notices: every few
 * minutes it alerts the managers of the handoffs still open past their time.
 */
class EscalateOverdueHandoffsCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas-guild:escalate-overdue-handoffs';

    protected $description = 'Alert the managers of every handoff still open past its time, once per handoff.';

    public function handle(): int
    {
        $escalated = 0;

        Handoff::query()
            ->isOverdueIs(true)
            ->whereNull('escalated_at')
            ->where('is_deleted', 0)
            ->chunkById(200, function (Collection $handoffs) use (&$escalated): void {
                foreach ($handoffs as $handoff) {
                    // One handoff that cannot be alerted, or whose app is gone, must not hold back the rest.
                    try {
                        $this->overwriteAppService(Apps::getById($handoff->apps_id));
                        $escalated += (int) new EscalateOverdueHandoffAction($handoff)->execute();
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

        $this->info($escalated . ' overdue handoff(s) escalated.');

        return self::SUCCESS;
    }
}
