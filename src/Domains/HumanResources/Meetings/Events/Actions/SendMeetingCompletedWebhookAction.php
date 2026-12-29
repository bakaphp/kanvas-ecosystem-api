<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Events\Actions;

use Baka\Http\Exceptions\SsrfException;
use Baka\Http\SafeUrl;
use Baka\Support\Str;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingSettingEnum;
use Kanvas\HumanResources\Meetings\Deliveries\Support\MeetingCompletedPayload;
use Kanvas\HumanResources\Meetings\Events\Enums\MeetingWebhookDeliveryStatusEnum;
use Kanvas\HumanResources\Meetings\Events\Models\MeetingWebhookDelivery;
use Kanvas\HumanResources\Meetings\Events\Support\MeetingWebhookSignature;

class SendMeetingCompletedWebhookAction
{
    private const int TIMEOUT_SECONDS = 30;

    public function __construct(
        protected readonly MeetingWebhookDelivery $delivery,
    ) {
    }

    /**
     * True when the call is over, delivered or refused for good; false when it is worth another try
     * (the receiver answered 5xx, or could not be reached).
     *
     * The address and the secret are read now, not when the delivery was queued: a company that
     * rotated its secret between two tries is signed with the new one.
     */
    public function execute(): bool
    {
        $company = $this->delivery->meeting->company;
        $url = Str::trimToNull((string) $company->get(MeetingSettingEnum::COMPLETED_WEBHOOK_URL->value));
        $secretKey = MeetingSettingEnum::COMPLETED_WEBHOOK_SECRET->value;

        if ($url === null) {
            return $this->giveUp('The company no longer has a meeting webhook.');
        }

        // A secret saved in the clear could be read back through the settings queries: it is not one.
        if (! $company->isSecret($secretKey)) {
            return $this->giveUp('The meeting webhook has no signing secret stored as a secret.');
        }

        $body = json_encode($this->payload(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timestamp = now()->getTimestamp();
        $this->delivery->increment('attempts');

        try {
            // A company admin typed this address: without the guard it reaches the cloud metadata and internal hosts.
            SafeUrl::assertSafe($url);

            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->withoutRedirecting()
                ->acceptJson()
                ->withHeaders([
                    MeetingWebhookSignature::EVENT_HEADER => MeetingCompletedPayload::EVENT,
                    MeetingWebhookSignature::DELIVERY_HEADER => $this->delivery->uuid,
                    MeetingWebhookSignature::TIMESTAMP_HEADER => (string) $timestamp,
                    MeetingWebhookSignature::SIGNATURE_HEADER => MeetingWebhookSignature::sign(
                        $body,
                        $timestamp,
                        (string) $company->get($secretKey)
                    ),
                ])
                ->withBody($body, 'application/json')
                ->post($url);
        } catch (SsrfException) {
            return $this->giveUp('The meeting webhook address is not a public https or http address.');
        } catch (ConnectionException) {
            return $this->tryLater('The meeting webhook could not be reached.');
        }

        if ($response->successful()) {
            $this->delivery->conclude(MeetingWebhookDeliveryStatusEnum::DELIVERED, responseStatus: $response->status());

            return true;
        }

        $reason = 'The meeting webhook answered ' . $response->status() . '.';

        // A redirect is not followed and a 4xx is the receiver refusing this request: neither changes on a retry.
        return $response->serverError()
            ? $this->tryLater($reason, $response->status())
            : $this->giveUp($reason, $response->status());
    }

    /**
     * No transcript text: the company's webhook takes the report of every member's meeting, and the
     * words themselves stay behind the owner's own read.
     *
     * @return array<string, mixed>
     */
    protected function payload(): array
    {
        $transcript = $this->delivery->transcript;

        return [
            'delivery_id' => $this->delivery->uuid,
            'created_at' => $this->delivery->created_at->toIso8601String(),
            'transcript_version' => $transcript?->version,
            ...new MeetingCompletedPayload($this->delivery->meeting)->toArray(includeTranscript: false),
        ];
    }

    protected function giveUp(string $reason, ?int $responseStatus = null): bool
    {
        $this->delivery->conclude(MeetingWebhookDeliveryStatusEnum::FAILED, $reason, $responseStatus);

        return true;
    }

    protected function tryLater(string $reason, ?int $responseStatus = null): bool
    {
        $this->delivery->conclude(MeetingWebhookDeliveryStatusEnum::PENDING, $reason, $responseStatus);

        return false;
    }
}
