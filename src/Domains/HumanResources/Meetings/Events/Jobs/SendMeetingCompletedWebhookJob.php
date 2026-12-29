<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Events\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\HumanResources\Meetings\Events\Actions\SendMeetingCompletedWebhookAction;
use Kanvas\HumanResources\Meetings\Events\Enums\MeetingWebhookDeliveryStatusEnum;
use Kanvas\HumanResources\Meetings\Events\Models\MeetingWebhookDelivery;
use Kanvas\HumanResources\Meetings\Notes\Jobs\GenerateMeetingNotesJob;
use Throwable;

/**
 * On the notes queue, which the meeting worker already consumes: one small POST per meeting version.
 */
class SendMeetingCompletedWebhookJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    /**
     * Seconds to wait before each new try of a receiver that answered 5xx or could not be reached.
     */
    public const array BACKOFF = [30, 120, 600, 1800];

    public int $tries = 5;

    /**
     * The delivery row goes with its meeting: a job queued for a deleted meeting has nothing to send.
     */
    public bool $deleteWhenMissingModels = true;

    public int $timeout = 60;

    public function __construct(
        public readonly MeetingWebhookDelivery $delivery,
    ) {
        $this->onQueue(GenerateMeetingNotesJob::QUEUE);
    }

    public function handle(): void
    {
        if ($this->delivery->refresh()->status !== MeetingWebhookDeliveryStatusEnum::PENDING) {
            return;
        }

        $this->overwriteAppService($this->delivery->meeting->app);

        if (new SendMeetingCompletedWebhookAction($this->delivery)->execute()) {
            return;
        }

        $attempt = $this->attempts();

        if ($attempt >= $this->tries) {
            $this->delivery->conclude(
                MeetingWebhookDeliveryStatusEnum::FAILED,
                $this->delivery->reason,
                $this->delivery->response_status
            );

            return;
        }

        // Released, not thrown: a receiver that is down is its owner's incident, not one of ours to report.
        $this->release(self::BACKOFF[$attempt - 1] ?? 1800);
    }

    /**
     * A worker killed mid-call, or a body that could not be built: left `pending` it would look owed for ever.
     */
    public function failed(Throwable $exception): void
    {
        try {
            if ($this->delivery->refresh()->status === MeetingWebhookDeliveryStatusEnum::PENDING) {
                $this->delivery->conclude(MeetingWebhookDeliveryStatusEnum::FAILED, 'The webhook call did not finish.');
            }
        } catch (Throwable) {
        }
    }
}
