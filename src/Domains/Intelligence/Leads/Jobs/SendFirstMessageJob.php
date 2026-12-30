<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Leads\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Leads\Actions\SendFirstMessageAction;
use Kanvas\Users\Models\Users;

final class SendFirstMessageJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    // A retry after a partial send would message the customer twice.
    public int $tries = 1;

    public function __construct(
        public readonly Apps $app,
        public readonly Lead $lead,
        public readonly ?Users $requestedBy = null,
    ) {
        // Where the automatic first message runs too; a batch here never delays a chat reply.
        $this->onQueue('workflow');
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        new SendFirstMessageAction($this->lead, $this->requestedBy)->execute();
    }
}
