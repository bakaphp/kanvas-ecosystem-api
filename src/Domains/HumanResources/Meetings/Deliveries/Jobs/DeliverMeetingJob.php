<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Deliveries\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Kanvas\HumanResources\Meetings\Deliveries\Actions\PerformMeetingDeliveryAction;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingDeliveryStatusEnum;
use Kanvas\HumanResources\Meetings\Deliveries\Models\MeetingDelivery;
use Kanvas\HumanResources\Meetings\Notes\Jobs\GenerateMeetingNotesJob;
use Throwable;

/**
 * The deliveries that are model calls: an agent's turn, the orchestrator's routing. On the notes
 * queue, which the meeting worker already consumes: at most one of these per meeting and target.
 */
class DeliverMeetingJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    /**
     * Once: a turn that already ran the agent's tools must not run them again.
     */
    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(
        public readonly MeetingDelivery $delivery,
    ) {
        $this->onQueue(GenerateMeetingNotesJob::QUEUE);
    }

    public function handle(): void
    {
        // One run per delivery: a job delivered twice must not wake the agent twice, whether the
        // first run has ended (status) or is still going on another worker (lock).
        $lock = Cache::lock('meeting-delivery-' . $this->delivery->getKey(), $this->timeout);

        if (! $lock->get()) {
            return;
        }

        try {
            if ($this->delivery->refresh()->status !== MeetingDeliveryStatusEnum::PENDING) {
                return;
            }

            $this->overwriteAppService($this->delivery->meeting->app);

            new PerformMeetingDeliveryAction($this->delivery)->execute();
        } finally {
            $lock->release();
        }
    }

    /**
     * A worker killed mid-run: left `pending`, the delivery would answer every later request as a
     * duplicate. Failed, asking again retries it.
     */
    public function failed(Throwable $exception): void
    {
        try {
            $this->delivery->failIfPending('The delivery was interrupted before it finished.');
        } catch (Throwable) {
        }
    }
}
