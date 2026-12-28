<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Mailgun;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Connections\Services\CommunicationReceivers;
use Kanvas\Communication\Messages\Actions\LinkDeliveryMessageAction;
use Kanvas\Communication\Messages\DataTransferObject\Content;
use Kanvas\Communication\Messages\DataTransferObject\Sender;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Webhooks\ProcessCommunicationWebhookJob;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Mailgun\Actions\FileEmailDeliveryAction;
use Kanvas\Connectors\Mailgun\Handlers\MailgunHandler;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Customers\Factories\PeopleFactory;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Actions\ProcessWebhookAttemptAction;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Tests\TestCase;

final class MailgunOpenEventsTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = [null, 'social', 'crm', 'workflow'];

    private Apps $kanvasApp;
    private Companies $company;
    private Users $user;
    private ReceiverWebhook $receiver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $this->user = auth()->user();
        $this->company = $this->user->getCurrentCompany();

        // Mailgun's events reach the one communication receiver; the provider is read off it.
        $this->receiver = new CommunicationReceivers()->ensure($this->kanvasApp, $this->company, MailgunHandler::slug());
    }

    /**
     * The open is the status of the email it opened. It used to add an "Opened email" line to the
     * conversation as well, one per open.
     */
    public function testAnOpenAddsNoLineToTheLeadOrThePerson(): void
    {
        $lead = Lead::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create();
        $delivery = $this->deliveryFor(null);
        $leadLinesBefore = ($lead->systemNotes ?? $lead->notes)->messages()->count();
        $peopleLinesBefore = $lead->people->findDefaultChannel()->messages()->count();

        $result = $this->deliver([
            'event-data' => [
                'id' => 'evt-' . uniqid(),
                'event' => 'opened',
                'timestamp' => microtime(true),
                'recipient' => 'prospect@example.com',
                'message' => ['headers' => ['message-id' => $delivery->external_id]],
                'user-variables' => [
                    'people_id' => (string) $lead->people->getId(),
                    'lead_id' => (string) $lead->getId(),
                ],
            ],
        ]);

        $this->assertSame('Recorded', $result['message']);
        $this->assertSame('read', $delivery->fresh()->status->value);
        $this->assertSame($leadLinesBefore, ($lead->systemNotes ?? $lead->notes)->messages()->count());
        $this->assertSame($peopleLinesBefore, $lead->people->findDefaultChannel()->messages()->count());
    }

    public function testAnOpenMailgunFlagsAsABotPrefetchRecordsNothing(): void
    {
        foreach (['apple', 'gmail', 'generic'] as $bot) {
            $result = $this->deliver([
                'event-data' => [
                    'id' => 'evt-' . uniqid(),
                    'event' => 'opened',
                    'recipient' => 'prospect@example.com',
                    'client-info' => ['bot' => $bot],
                ],
            ]);

            $this->assertSame('Automated open (' . $bot . '), ignored', $result['message']);
        }
    }

    public function testAnOpenWithAnEmptyBotFieldIsAHumanAndIsRecorded(): void
    {
        $delivery = $this->deliveryFor(null);

        $result = $this->deliver([
            'event-data' => [
                'id' => 'evt-' . uniqid(),
                'event' => 'opened',
                'timestamp' => microtime(true),
                'recipient' => 'prospect@example.com',
                'client-info' => ['bot' => '', 'client-type' => 'browser'],
                'message' => ['headers' => ['message-id' => $delivery->external_id]],
            ],
        ]);

        $this->assertSame($delivery->getId(), $result['delivery_id']);
        $this->assertSame('read', $delivery->fresh()->status->value);
    }

    public function testAnOpenOfAnEmailWithNoDeliveryOnRecordIsIgnored(): void
    {
        $people = $this->seedPeople();
        $before = $people->findDefaultChannel()->messages()->count();

        $result = $this->deliver([
            'event-data' => [
                'id' => 'evt-' . uniqid(),
                'event' => 'opened',
                'recipient' => 'prospect@example.com',
                'user-variables' => ['people_id' => (string) $people->getId()],
            ],
        ]);

        $this->assertSame('Open matches no delivery or campaign recipient, nothing to record', $result['message']);
        $this->assertSame($before, $people->findDefaultChannel()->messages()->count());
    }

    public function testTheSameEventIdDeliveredTwiceIsRecordedOnce(): void
    {
        $delivery = $this->deliveryFor(null);
        $payload = [
            'event-data' => [
                'id' => 'evt-' . uniqid(),
                'event' => 'opened',
                'timestamp' => microtime(true),
                'recipient' => 'prospect@example.com',
                'message' => ['headers' => ['message-id' => $delivery->external_id]],
            ],
        ];

        $first = $this->deliver($payload);
        $second = $this->deliver($payload);

        $this->assertSame($delivery->getId(), $first['delivery_id']);
        $this->assertSame('Duplicate delivery', $second['message']);
    }

    public function testTheFirstOpenOfACampaignEmailMarksTheSlotOpenedAndCountsOnTheCampaign(): void
    {
        $people = $this->seedPeople();
        $recipient = $this->seedCampaignRecipient($people, $this->company);

        $result = $this->deliver($this->campaignOpen($people, $recipient));

        $this->assertSame($recipient->getId(), $result['campaign_recipient_id']);
        $this->assertTrue($result['campaign_first_open']);

        $recipient->refresh();
        $this->assertSame(CampaignRecipientStatusEnum::OPENED->value, $recipient->status);
        $this->assertNotNull($recipient->opened_at);
        $this->assertSame(1, $recipient->open_count);
        $this->assertSame(1, $recipient->campaign->opened_count);
    }

    public function testALaterOpenOnlyBumpsTheSlotsOpenCountNotTheCampaignsOpenedCount(): void
    {
        $people = $this->seedPeople();
        $recipient = $this->seedCampaignRecipient($people, $this->company);

        $this->deliver($this->campaignOpen($people, $recipient));
        $firstOpenedAt = $recipient->refresh()->opened_at;
        $result = $this->deliver($this->campaignOpen($people, $recipient));

        $this->assertFalse($result['campaign_first_open']);

        $recipient->refresh();
        $this->assertSame(2, $recipient->open_count);
        $this->assertEquals($firstOpenedAt, $recipient->opened_at);
        $this->assertSame(1, $recipient->campaign->opened_count);
    }

    public function testACampaignRecipientFromAnotherCompanyIsNotTouched(): void
    {
        $people = $this->seedPeople();
        $recipient = $this->seedCampaignRecipient($people, Companies::factory()->create());

        $result = $this->deliver($this->campaignOpen($people, $recipient));

        $this->assertArrayNotHasKey('campaign_recipient_id', $result);
        $this->assertStringContainsString('not found in this tenant', $result['campaign_recipient']);

        $recipient->refresh();
        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $recipient->status);
        $this->assertSame(0, $recipient->open_count);
        $this->assertSame(0, $recipient->campaign->opened_count);
    }

    /**
     * One sending domain serves several companies and Mailgun calls one receiver for all of them:
     * the open lands on the delivery of the company that sent the mail.
     */
    public function testAnOpenReachingAnotherCompanysReceiverIsRecordedOnTheCompanyThatSentTheMail(): void
    {
        $sender = Companies::factory()->create(['users_id' => $this->user->getId()]);
        $people = PeopleFactory::new()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($sender->getId())
            ->withUserId($this->user->getId())
            ->create();
        $delivery = new FileEmailDeliveryAction(
            app: $this->kanvasApp,
            company: $sender,
            sender: Sender::system(),
            to: 'prospect@example.com',
            content: Content::text('Here is your quote')->withSubject('Your quote'),
        )->accepted('<' . Str::random(20) . '@mg.example.com>');

        $result = $this->deliver([
            'event-data' => [
                'id' => 'evt-' . uniqid(),
                'event' => 'opened',
                'timestamp' => microtime(true),
                'recipient' => 'prospect@example.com',
                'message' => ['headers' => ['message-id' => $delivery->external_id]],
                'user-variables' => ['people_id' => (string) $people->getId()],
            ],
        ]);

        $this->assertSame($delivery->getId(), $result['delivery_id']);
        $this->assertSame('read', $delivery->fresh()->status->value);
        $this->assertSame(0, $people->findDefaultChannel()->messages()->count());
    }

    public function testAnOpenMarksTheEmailsDeliveryAndItsMessageRead(): void
    {
        $message = Message::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create(['users_id' => $this->user->getId(), 'message' => ['content' => 'Here is your quote']]);
        $delivery = $this->deliveryFor($message);

        $result = $this->deliver([
            'event-data' => [
                'id' => 'evt-' . uniqid(),
                'event' => 'opened',
                'timestamp' => microtime(true),
                'recipient' => 'prospect@example.com',
                'message' => ['headers' => ['message-id' => $delivery->external_id]],
            ],
        ]);

        $this->assertSame($delivery->getId(), $result['delivery_id']);
        $this->assertSame('read', $delivery->fresh()->status->value);
        $this->assertSame('read', $message->fresh()->getMessage()['delivery']['status']);
        $this->assertSame('Recorded', $result['message']);
    }

    public function testABotOpenDoesNotMarkTheDeliveryRead(): void
    {
        $delivery = $this->deliveryFor(null);

        $this->deliver([
            'event-data' => [
                'id' => 'evt-' . uniqid(),
                'event' => 'opened',
                'client-info' => ['bot' => 'apple'],
                'message' => ['headers' => ['message-id' => $delivery->external_id]],
            ],
        ]);

        $this->assertSame('accepted', $delivery->fresh()->status->value);
    }

    private function deliveryFor(?Message $message): Delivery
    {
        $agent = Agent::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create(['user_id' => $this->user->getId()]);

        $delivery = new FileEmailDeliveryAction(
            app: $agent->app,
            company: $agent->company,
            sender: Sender::agent($agent),
            to: 'prospect@example.com',
            content: Content::text('Here is your quote')->withSubject('Your quote'),
        )->accepted('<' . Str::random(20) . '@mg.example.com>');

        if ($message !== null) {
            new LinkDeliveryMessageAction($message)->execute([
                'provider' => MailgunHandler::slug(),
                'provider_message_id' => $delivery->external_id,
            ]);
        }

        return $delivery->refresh();
    }

    private function seedCampaignRecipient(People $people, Companies $company): CampaignRecipient
    {
        $campaign = new Campaign();
        $campaign->apps_id = $this->kanvasApp->getId();
        $campaign->companies_id = $company->getId();
        $campaign->users_id = $this->user->getId();
        $campaign->channel = 'email';
        $campaign->message = 'Batch body';
        $campaign->status = CampaignStatusEnum::SENT->value;
        $campaign->total_recipients = 1;
        $campaign->sent_count = 1;
        $campaign->saveOrFail();

        $recipient = CampaignRecipient::pending($campaign, leadId: null, peopleId: $people->getId());
        $recipient->status = CampaignRecipientStatusEnum::SENT->value;
        $recipient->saveOrFail();

        return $recipient;
    }

    private function campaignOpen(People $people, CampaignRecipient $recipient): array
    {
        return [
            'event-data' => [
                'id' => 'evt-' . uniqid(),
                'event' => 'opened',
                'recipient' => 'prospect@example.com',
                'user-variables' => [
                    'people_id' => (string) $people->getId(),
                    'campaign_recipient_id' => (string) $recipient->getId(),
                ],
            ],
        ];
    }

    private function seedPeople(): People
    {
        return PeopleFactory::new()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->withUserId($this->user->getId())
            ->create();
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
