<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Mailgun;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Connections\Services\CommunicationReceivers;
use Kanvas\Communication\Messages\DataTransferObject\Content;
use Kanvas\Communication\Messages\DataTransferObject\Sender;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Webhooks\ProcessCommunicationWebhookJob;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Mailgun\Actions\FileEmailDeliveryAction;
use Kanvas\Connectors\Mailgun\Handlers\MailgunHandler;
use Kanvas\Guild\Campaigns\Enums\CampaignEventStateEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Models\CampaignEvent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Notifications\Actions\EnsureMarketingNotificationTypeAction;
use Kanvas\Notifications\Models\EmailSuppression;
use Kanvas\Notifications\Models\UsersNotificationsSettings;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Actions\ProcessWebhookAttemptAction;
use Kanvas\Workflow\Models\ReceiverWebhook;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\MakesCampaignProviderEvents;
use Tests\Traits\MakesCampaignUsers;

#[Group('serial')]
final class MailgunCampaignEventsTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCampaignProviderEvents;
    use MakesCampaignUsers;

    protected array $connectionsToTransact = [null, 'social', 'crm', 'workflow', 'ecosystem'];

    private Apps $tenant;
    private Companies $company;
    private ReceiverWebhook $receiver;

    protected function setUp(): void
    {
        parent::setUp();

        config(['campaigns.signing_secret' => 'mailgun-events-secret', 'campaigns.previous_signing_secret' => null]);

        $this->tenant = app(Apps::class);
        $this->company = auth()->user()->getCurrentCompany();
        $this->receiver = new CommunicationReceivers()->ensure($this->tenant, $this->company, MailgunHandler::slug());
        new EnsureMarketingNotificationTypeAction($this->tenant)->execute();
    }

    public function testACampaignEventWithNoDeliveryOnRecordSettlesTheRecipientRow(): void
    {
        [$user, $row, $routing] = $this->campaignEmail(CampaignRecipientStatusEnum::UNCONFIRMED);

        $result = $this->deliver($this->payload('delivered', $routing, $user));

        $this->assertSame('Campaign recipient settled', $result['message']);
        $this->assertSame(CampaignRecipientStatusEnum::DELIVERED->value, $row->refresh()->status);
    }

    public function testATemporaryFailureReadsAsSentAndNeverAsFailed(): void
    {
        [$user, $row, $routing] = $this->campaignEmail(CampaignRecipientStatusEnum::UNCONFIRMED);

        $this->deliver($this->payload(
            'failed',
            $routing,
            $user,
            ['severity' => 'temporary']
        ));

        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $row->refresh()->status);
        $this->assertNull($this->suppression($user));
    }

    public function testAPermanentFailureFailsTheRowAndSuppressesTheAddress(): void
    {
        [$user, $row, $routing] = $this->campaignEmail(CampaignRecipientStatusEnum::SENT);

        $this->deliver($this->payload('failed', $routing, $user, [
            'severity' => 'permanent',
            'delivery-status' => ['code' => 550, 'message' => 'No such user'],
        ]));

        $this->assertSame(CampaignRecipientStatusEnum::FAILED->value, $row->refresh()->status);
        $this->assertSame('550', $this->suppression($user)->provider_code);
        $this->assertSame('mailgun', $this->suppression($user)->source);
    }

    public function testAnUnsubscribeTurnsMarketingOffThroughTheWebhook(): void
    {
        [$user, , $routing] = $this->campaignEmail(CampaignRecipientStatusEnum::DELIVERED);
        $eventId = 'evt-' . Str::random(10);

        $unsubscribed = $this->payload(
            'unsubscribed',
            $routing,
            $user,
            ['id' => $eventId]
        );
        $this->deliver($unsubscribed);
        $this->deliver($unsubscribed);

        $this->assertSame(
            CampaignEventStateEnum::APPLIED,
            CampaignEvent::query()->where('provider_event_id', $eventId)->firstOrFail()->state
        );
        $this->assertSame(1, CampaignEvent::query()->where('provider_event_id', $eventId)->count());
        $this->assertEquals(
            0,
            UsersNotificationsSettings::query()
                ->where('users_id', $user->getId())
                ->where('apps_id', $this->tenant->getId())
                ->value('is_enabled')
        );
    }

    public function testAnEventWithADeliveryOnRecordStaysOnTheCommunicationPath(): void
    {
        [$user, $row, $routing] = $this->campaignEmail(CampaignRecipientStatusEnum::SENT);
        $delivery = $this->deliveryFor($user->email);

        $result = $this->deliver($this->payload(
            'delivered',
            $routing,
            $user,
            ['message' => ['headers' => ['message-id' => $delivery->external_id]]]
        ));

        $this->assertSame('Mailgun delivery event recorded', $result['message']);
        $this->assertSame($delivery->getId(), $result['delivery_id']);
        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $row->refresh()->status);
    }

    public function testARejectedEventFailsTheRowAndSuppressesTheAddress(): void
    {
        [$user, $row, $routing] = $this->campaignEmail(CampaignRecipientStatusEnum::SENT);

        $this->deliver($this->payload(
            'rejected',
            $routing,
            $user,
            ['reason' => 'suppress-bounce']
        ));

        $this->assertSame(CampaignRecipientStatusEnum::FAILED->value, $row->refresh()->status);
        $this->assertNotNull($this->suppression($user));
    }

    public function testAForgedRecipientUuidFallsThroughToTheCommunicationPath(): void
    {
        [$user, $row, $routing] = $this->campaignEmail(CampaignRecipientStatusEnum::SENT);
        $routing['sig'] = str_repeat('0', strlen((string) $routing['sig']));

        $result = $this->deliver($this->payload('delivered', $routing, $user));

        $this->assertSame('No outbound email on record for this Message-Id, ignored', $result['message']);
        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $row->refresh()->status);
    }

    public function testAnEventWithoutCampaignRoutingStaysOnTheCommunicationPath(): void
    {
        $result = $this->deliver([
            'event-data' => [
                'id' => 'evt-' . Str::random(10),
                'event' => 'delivered',
                'timestamp' => microtime(true),
                'recipient' => 'prospect@example.com',
                'message' => ['headers' => ['message-id' => '<' . Str::random(12) . '@mg.example.com>']],
            ],
        ]);

        $this->assertSame('No outbound email on record for this Message-Id, ignored', $result['message']);
    }

    private function campaignEmail(CampaignRecipientStatusEnum $status): array
    {
        $user = $this->member();
        $campaign = $this->userCampaign($this->tenant, $this->company);
        $row = $this->userRow($campaign, $user, $status);

        return [$user, $row, $this->routingFor($campaign, $user, $row)];
    }

    private function payload(
        string $event,
        array $routing,
        Users $user,
        array $extra = []
    ): array {
        return [
            'event-data' => [
                'id' => 'evt-' . Str::random(10),
                'event' => $event,
                'timestamp' => microtime(true),
                'recipient' => $user->email,
                'user-variables' => $routing,
                ...$extra,
            ],
        ];
    }

    private function suppression(Users $user): ?EmailSuppression
    {
        return EmailSuppression::query()
            ->where('apps_id', $this->tenant->getId())
            ->where('email', EmailSuppression::normalizeEmail($user->email))
            ->first();
    }

    private function deliveryFor(string $to): Delivery
    {
        $agent = Agent::factory()
            ->withAppId($this->tenant->getId())
            ->withCompanyId($this->company->getId())
            ->create(['user_id' => auth()->user()->getId()]);

        return new FileEmailDeliveryAction(
            app: $agent->app,
            company: $agent->company,
            sender: Sender::agent($agent),
            to: $to,
            content: Content::text('Hello')->withSubject('Hello'),
        )->accepted('<' . Str::random(20) . '@mg.example.com>')->refresh();
    }

    private function deliver(array $payload): array
    {
        $request = Request::create(
            'https://localhost/v1/receiver/' . $this->receiver->uuid,
            'POST',
            $payload,
        );

        $webhookRequest = new ProcessWebhookAttemptAction($this->receiver, $request)->execute();
        $result = new ProcessCommunicationWebhookJob($webhookRequest)->handle();

        if (! is_array($result)) {
            $this->fail('Job failed: ' . json_encode($webhookRequest->refresh()->exception['message'] ?? 'unknown'));
        }

        return $result;
    }
}
