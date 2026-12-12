<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Mailgun;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Connections\Services\CommunicationReceivers;
use Kanvas\Communication\Messages\Actions\LinkDeliveryMessageAction;
use Kanvas\Communication\Messages\DataTransferObject\Content;
use Kanvas\Communication\Messages\DataTransferObject\Sender;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Messages\Models\DeliveryEvent;
use Kanvas\Communication\Webhooks\ProcessCommunicationWebhookJob;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Mailgun\Actions\FileEmailDeliveryAction;
use Kanvas\Connectors\Mailgun\Handlers\MailgunHandler;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Customers\Enums\ContactValidationStatusEnum;
use Kanvas\Guild\Customers\Factories\PeopleFactory;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Social\Channels\Actions\CreateChannelAction;
use Kanvas\Social\Channels\DataTransferObject\Channel as ChannelDto;
use Kanvas\Social\Messages\Events\MessageDeliveryStatusEvent;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Actions\ProcessWebhookAttemptAction;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Tests\TestCase;

final class MailgunDeliveryEventsTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = [null, 'social', 'crm', 'workflow'];

    private Apps $kanvasApp;
    private Companies $company;
    private Users $user;
    private ReceiverWebhook $receiver;
    private string $email;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $this->user = auth()->user();
        $this->company = $this->user->getCurrentCompany();
        $this->email = 'prospect-' . Str::lower(Str::random(10)) . '@example.com';

        // Mailgun's events reach the one communication receiver; the provider is read off it.
        $this->receiver = new CommunicationReceivers()->ensure($this->kanvasApp, $this->company, MailgunHandler::slug());
    }

    public function testDeliveredMarksTheDeliveryAndTheMessageAndPushesIt(): void
    {
        Event::fake([MessageDeliveryStatusEvent::class]);
        $message = $this->createMessage();
        $this->attachToChannel($message);
        $delivery = $this->deliveryFor($message);

        $result = $this->deliver($this->event('delivered', $delivery->external_id));

        $this->assertSame('delivered', $result['status']);
        $this->assertSame('delivered', $delivery->fresh()->status->value);

        $onMessage = $message->fresh()->getMessage()['delivery'];
        $this->assertSame('mailgun', $onMessage['provider']);
        $this->assertSame('delivered', $onMessage['status']);
        $this->assertSame($delivery->external_id, $onMessage['message_sid']);
        $this->assertNull($onMessage['error_code']);

        Event::assertDispatched(
            MessageDeliveryStatusEvent::class,
            fn (MessageDeliveryStatusEvent $event): bool => $event->delivery['status'] === 'delivered'
                && $event->delivery['provider'] === 'mailgun'
        );
    }

    public function testAPermanentFailureMarksTheAddressBouncedAndKeepsTheSmtpCode(): void
    {
        $people = $this->seedPeople();
        $message = $this->createMessage();
        $delivery = $this->deliveryFor($message);

        $this->deliver($this->event('failed', $delivery->external_id, [
            'severity' => 'permanent',
            'reason' => 'bounce',
            'delivery-status' => ['code' => 550, 'description' => 'No such user'],
        ]));

        $delivery->refresh();
        $this->assertSame('failed', $delivery->status->value);
        $this->assertSame('550', $delivery->error_code);
        $this->assertSame('No such user', $delivery->error);

        $onMessage = $message->fresh()->getMessage()['delivery'];
        $this->assertSame('failed', $onMessage['status']);
        $this->assertSame('550', $onMessage['error_code']);
        $this->assertSame('No such user', $onMessage['error_message']);

        $this->assertSame(ContactValidationStatusEnum::HARD_BOUNCE, $this->emailContact($people)->validation_status);
        $this->assertFalse((bool) $people->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value));
    }

    public function testATemporaryFailureAfterDeliveryDoesNotUndoIt(): void
    {
        $people = $this->seedPeople();
        $message = $this->createMessage();
        $delivery = $this->deliveryFor($message);

        $this->deliver($this->event('delivered', $delivery->external_id));
        $this->deliver($this->event('failed', $delivery->external_id, [
            'severity' => 'temporary',
            'delivery-status' => ['code' => 421, 'message' => 'Try again later'],
        ]));

        $this->assertSame('delivered', $delivery->fresh()->status->value);
        $this->assertSame('delivered', $message->fresh()->getMessage()['delivery']['status']);
        $this->assertSame(ContactValidationStatusEnum::VALID, $this->emailContact($people)->validation_status);

        $events = DeliveryEvent::query()->where('delivery_id', $delivery->getId())->pluck('provider_status')->all();
        $this->assertEqualsCanonicalizing(['delivered', 'temporary_failure'], $events);
    }

    public function testAReplayedEventIsRecordedOnce(): void
    {
        $delivery = $this->deliveryFor($this->createMessage());
        $event = $this->event('delivered', $delivery->external_id);

        $this->deliver($event);
        $result = $this->deliver($event);

        $this->assertSame('Mailgun event already recorded', $result['message']);
        $this->assertSame(1, DeliveryEvent::query()->where('delivery_id', $delivery->getId())->count());
    }

    public function testASpamComplaintIsAStopRequestForThePerson(): void
    {
        $people = $this->seedPeople();
        $delivery = $this->deliveryFor($this->createMessage());

        $this->deliver($this->event('delivered', $delivery->external_id));
        $this->deliver($this->event('complained', $delivery->external_id));

        $this->assertSame('delivered', $delivery->fresh()->status->value);
        $this->assertTrue(
            DeliveryEvent::query()->where('delivery_id', $delivery->getId())->where('provider_status', 'complained')->exists()
        );
        $this->assertTrue((bool) $people->fresh()->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value));
        $this->assertSame(1, (int) $this->emailContact($people)->is_opt_out);
    }

    public function testAnEventForAnotherAppsEmailIsIgnored(): void
    {
        $delivery = $this->deliveryFor($this->createMessage());
        $delivery->forceFill(['apps_id' => $this->kanvasApp->getId() + 100000])->saveOrFail();

        $result = $this->deliver($this->event('delivered', $delivery->external_id));

        $this->assertSame('No outbound email on record for this Message-Id, ignored', $result['message']);
    }

    public function testAnEmailWeNeverSentIsIgnored(): void
    {
        $result = $this->deliver($this->event('delivered', 'unknown-' . Str::random(8) . '@mg.example.com'));

        $this->assertSame('No outbound email on record for this Message-Id, ignored', $result['message']);
    }

    public function testAnOpenReadsAsReadAndALateDeliveredDoesNotUndoIt(): void
    {
        $message = $this->createMessage();
        $delivery = $this->deliveryFor($message);

        $this->deliver($this->event('opened', $delivery->external_id));
        $this->deliver($this->event('delivered', $delivery->external_id));

        $this->assertSame('read', $delivery->fresh()->status->value);
        $this->assertSame('read', $message->fresh()->getMessage()['delivery']['status']);
    }

    public function testADeliveredEmailVerifiesTheAddressOnce(): void
    {
        $people = $this->seedPeople();
        $first = $this->deliveryFor($this->createMessage());
        $second = $this->deliveryFor($this->createMessage());

        $this->deliver($this->event('delivered', $first->external_id, ['timestamp' => time() - 60]));
        $verifiedAt = $this->emailContact($people)->verified_at;
        $this->deliver($this->event('delivered', $second->external_id));

        $contact = $this->emailContact($people);
        $this->assertSame(ContactValidationStatusEnum::VALID, $contact->validation_status);
        $this->assertNotNull($verifiedAt);
        $this->assertTrue($verifiedAt->equalTo($contact->verified_at), 'a later delivery does not rewrite the row');
    }

    public function testAnOpenVerifiesTheAddress(): void
    {
        $people = $this->seedPeople();
        $delivery = $this->deliveryFor($this->createMessage());

        $this->deliver($this->event('opened', $delivery->external_id));

        $this->assertNotNull($this->emailContact($people)->verified_at);
    }

    public function testAPermanentFailureClearsTheVerification(): void
    {
        $people = $this->seedPeople();
        $delivered = $this->deliveryFor($this->createMessage());
        $bounced = $this->deliveryFor($this->createMessage());

        $this->deliver($this->event('delivered', $delivered->external_id, ['timestamp' => time() - 3600]));
        $this->deliver($this->event('failed', $bounced->external_id, ['severity' => 'permanent']));

        $contact = $this->emailContact($people);
        $this->assertSame(ContactValidationStatusEnum::HARD_BOUNCE, $contact->validation_status);
        $this->assertNull($contact->verified_at);
    }

    public function testADeliveryAfterABounceVerifiesTheAddressAgain(): void
    {
        $people = $this->seedPeople();
        $bounced = $this->deliveryFor($this->createMessage());
        $delivered = $this->deliveryFor($this->createMessage());

        $this->deliver($this->event('failed', $bounced->external_id, [
            'severity' => 'permanent',
            'timestamp' => time() - 3600,
        ]));
        $this->deliver($this->event('delivered', $delivered->external_id));

        $contact = $this->emailContact($people);
        $this->assertSame(ContactValidationStatusEnum::VALID, $contact->validation_status);
        $this->assertNull($contact->bounced_at);
        $this->assertNotNull($contact->verified_at);
    }

    /**
     * Mailgun does not promise order: an event that arrives late carries its own time, and an older
     * one never undoes a newer outcome.
     */
    public function testALateDeliveredDoesNotUndoANewerBounce(): void
    {
        $people = $this->seedPeople();
        $older = $this->deliveryFor($this->createMessage());
        $newer = $this->deliveryFor($this->createMessage());

        $this->deliver($this->event('failed', $newer->external_id, ['severity' => 'permanent']));
        $this->deliver($this->event('delivered', $older->external_id, ['timestamp' => time() - 3600]));

        $contact = $this->emailContact($people);
        $this->assertSame(ContactValidationStatusEnum::HARD_BOUNCE, $contact->validation_status);
        $this->assertNull($contact->verified_at);
    }

    public function testALateBounceDoesNotUndoANewerVerification(): void
    {
        $people = $this->seedPeople();
        $newer = $this->deliveryFor($this->createMessage());
        $older = $this->deliveryFor($this->createMessage());

        $this->deliver($this->event('delivered', $newer->external_id));
        $this->deliver($this->event('failed', $older->external_id, [
            'severity' => 'permanent',
            'timestamp' => time() - 3600,
        ]));

        $contact = $this->emailContact($people);
        $this->assertSame(ContactValidationStatusEnum::VALID, $contact->validation_status);
        $this->assertNotNull($contact->verified_at);
    }

    public function testTwoBouncesOutOfOrderStillOutrankADeliveryBetweenThem(): void
    {
        $people = $this->seedPeople();
        $lastBounce = $this->deliveryFor($this->createMessage());
        $firstBounce = $this->deliveryFor($this->createMessage());
        $between = $this->deliveryFor($this->createMessage());

        $this->deliver($this->event('failed', $lastBounce->external_id, ['severity' => 'permanent']));
        $this->deliver($this->event('failed', $firstBounce->external_id, [
            'severity' => 'permanent',
            'timestamp' => time() - 7200,
        ]));
        $this->deliver($this->event('delivered', $between->external_id, ['timestamp' => time() - 3600]));

        $contact = $this->emailContact($people);
        $this->assertSame(ContactValidationStatusEnum::HARD_BOUNCE, $contact->validation_status);
        $this->assertNull($contact->verified_at);
    }

    private function event(string $event, string $messageId, array $extra = []): array
    {
        return [
            'signature' => ['token' => 'token', 'timestamp' => (string) time(), 'signature' => 'signature'],
            'event-data' => array_merge([
                'id' => 'evt-' . Str::random(16),
                'event' => $event,
                'timestamp' => microtime(true),
                'recipient' => $this->email,
                'message' => ['headers' => ['message-id' => $messageId]],
            ], $extra),
        ];
    }

    private function deliveryFor(Message $message): Delivery
    {
        $agent = Agent::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create(['user_id' => $this->user->getId()]);

        $delivery = new FileEmailDeliveryAction(
            app: $agent->app,
            company: $agent->company,
            sender: Sender::agent($agent),
            to: $this->email,
            content: Content::text('Here is your quote')->withSubject('Your quote'),
        )->accepted('<' . Str::random(20) . '@mg.example.com>');

        new LinkDeliveryMessageAction($message)->execute([
            'provider' => MailgunHandler::slug(),
            'provider_message_id' => $delivery->external_id,
        ]);

        return $delivery->refresh();
    }

    private function seedPeople(): People
    {
        $people = PeopleFactory::new()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->withUserId($this->user->getId())
            ->create();
        $people->addEmail(strtoupper($this->email));

        return $people;
    }

    private function emailContact(People $people): Contact
    {
        return $people->contacts()
            ->whereIn('contacts_types_id', Contact::EMAIL_TYPES)
            ->whereRaw('LOWER(value) = ?', [$this->email])
            ->firstOrFail();
    }

    private function createMessage(): Message
    {
        return Message::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create([
                'users_id' => $this->user->getId(),
                'message' => ['content' => 'Here is your quote'],
            ]);
    }

    private function attachToChannel(Message $message): void
    {
        SystemModules::firstOrCreate(
            ['model_name' => People::class, 'apps_id' => $this->kanvasApp->getId()],
            ['name' => 'People', 'slug' => 'people', 'description' => 'People system module']
        );
        $people = $this->seedPeople();

        $channel = new CreateChannelAction(
            ChannelDto::from([
                'apps' => $this->kanvasApp,
                'companies' => $this->company,
                'users' => $this->user,
                'entity_id' => $people->getId(),
                'entity_namespace' => People::class,
                'name' => 'Email ' . $people->getId(),
                'slug' => 'email-delivery-' . $people->getId(),
            ])
        )->execute();
        $channel->messages()->attach($message->getId(), ['users_id' => $this->user->getId()]);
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
