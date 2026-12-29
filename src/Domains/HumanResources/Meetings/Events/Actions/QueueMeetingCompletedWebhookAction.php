<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Events\Actions;

use Baka\Support\Str;
use Illuminate\Database\UniqueConstraintViolationException;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingSettingEnum;
use Kanvas\HumanResources\Meetings\Deliveries\Support\MeetingCompletedPayload;
use Kanvas\HumanResources\Meetings\Events\Enums\MeetingWebhookDeliveryStatusEnum;
use Kanvas\HumanResources\Meetings\Events\Jobs\SendMeetingCompletedWebhookJob;
use Kanvas\HumanResources\Meetings\Events\Models\MeetingWebhookDelivery;
use Kanvas\HumanResources\Meetings\Transcripts\Models\MeetingTranscript;

class QueueMeetingCompletedWebhookAction
{
    public function __construct(
        protected readonly MeetingTranscript $transcript,
    ) {
    }

    /**
     * Once per meeting and transcript version: the row is the lock, so notes written again from the
     * same version (a retried job, a rewrite with another template) queue nothing. Null when the
     * company has no webhook, or this version was already queued.
     */
    public function execute(): ?MeetingWebhookDelivery
    {
        $meeting = $this->transcript->meeting;

        $url = $meeting->company->get(MeetingSettingEnum::COMPLETED_WEBHOOK_URL->value);

        if (Str::trimToNull((string) $url) === null) {
            return null;
        }

        try {
            $delivery = MeetingWebhookDelivery::query()->firstOrCreate(
                [
                    'meetings_id' => $meeting->getId(),
                    'meeting_transcripts_id' => $this->transcript->getId(),
                    'event' => MeetingCompletedPayload::EVENT,
                ],
                ['status' => MeetingWebhookDeliveryStatusEnum::PENDING->value]
            );
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        if (! $delivery->wasRecentlyCreated) {
            return null;
        }

        SendMeetingCompletedWebhookJob::dispatch($delivery);

        return $delivery;
    }
}
