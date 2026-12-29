<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Deliveries\Actions;

use Baka\Http\Exceptions\SsrfException;
use Baka\Http\SafeUrl;
use Illuminate\Support\Facades\Http;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingDeliveryStatusEnum;
use Kanvas\HumanResources\Meetings\Deliveries\Models\MeetingDelivery;
use Kanvas\HumanResources\Meetings\Deliveries\Support\MeetingCompletedPayload;
use Throwable;

/**
 * The owner's own webhook (`webhook_meeting` user setting) takes the meeting in place of the
 * company's orchestrator: a person who set one wants their meetings there and nowhere else, so a
 * webhook that fails is a failed delivery, never a reason to hand the meeting to the orchestrator.
 */
class DeliverMeetingToUserWebhookAction
{
    private const int TIMEOUT_SECONDS = 30;

    public function __construct(
        protected readonly MeetingDelivery $delivery,
        protected readonly string $url,
    ) {
    }

    public function execute(): MeetingDelivery
    {
        $host = (string) parse_url($this->url, PHP_URL_HOST);

        try {
            // A person typed this address: without the guard it reaches the cloud metadata and internal hosts.
            SafeUrl::assertSafe($this->url);

            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->withoutRedirecting()
                ->acceptJson()
                ->post(
                    $this->url,
                    new MeetingCompletedPayload($this->delivery->meeting)->toArray($this->delivery->include_transcript)
                );
        } catch (SsrfException) {
            return $this->delivery->fail('The meeting webhook address cannot be used: it is not a public https or http address.');
        } catch (Throwable $e) {
            report($e);

            return $this->delivery->fail(sprintf('The meeting webhook at %s could not be reached.', $host));
        }

        return $response->successful()
            ? $this->delivery->conclude(
                MeetingDeliveryStatusEnum::DELIVERED,
                sprintf('Sent to your meeting webhook at %s.', $host)
            )
            : $this->delivery->fail(sprintf('The meeting webhook at %s answered %d.', $host, $response->status()));
    }
}
