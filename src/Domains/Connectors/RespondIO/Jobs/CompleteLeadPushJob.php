<?php

declare(strict_types=1);

namespace Kanvas\Connectors\RespondIO\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Connectors\RespondIO\Actions\PushLeadAction;
use Kanvas\Connectors\RespondIO\Exceptions\ContactNotReadyException;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * A lead push that had to wait for Respond.io to finish creating the contact.
 *
 * One per lead: two running side by side would both find no note sent yet and post every comment twice.
 */
final class CompleteLeadPushJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    /**
     * Respond.io says "a few minutes" and gives no number. This wait and the ones after it come to
     * a little over half an hour before giving up.
     */
    public const int FIRST_DELAY_IN_SECONDS = 60;

    private const array RETRY_DELAYS_IN_SECONDS = [60, 120, 300, 600, 900];

    public int $tries = 6;

    /**
     * Longer than every wait together, so a job that was lost does not block the lead for good.
     */
    public int $uniqueFor = 3600;

    public function __construct(
        public readonly Lead $lead,
        public readonly ?string $lifecycleStage = null,
        public readonly ?int $firstMessageChannelId = null
    ) {
    }

    public function uniqueId(): string
    {
        return (string) $this->lead->getId();
    }

    /**
     * A contact still not ready is released, not thrown: a throw is reported on every attempt, and
     * this is only worth a report once the waiting is over.
     */
    public function handle(): void
    {
        $this->overwriteAppService($this->lead->app);

        try {
            // A job queued by a release without a property is unserialized with it uninitialized,
            // and reading it bare is a fatal on every attempt.
            new PushLeadAction($this->lead, $this->lifecycleStage, $this->firstMessageChannelId ?? null)->push();
        } catch (ContactNotReadyException $exception) {
            $delay = self::RETRY_DELAYS_IN_SECONDS[$this->attempts() - 1] ?? null;

            if ($delay === null) {
                throw $exception;
            }

            $this->release($delay);
        }
    }
}
