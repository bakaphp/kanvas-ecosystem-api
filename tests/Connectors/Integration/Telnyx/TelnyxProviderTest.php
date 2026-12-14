<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Telnyx;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Kanvas\Communication\Connections\Services\CommunicationReceivers;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Support\ProviderRegistry;
use Kanvas\Communication\Support\TransportManager;
use Kanvas\Communication\Webhooks\ProcessCommunicationWebhookJob;
use Kanvas\Connectors\Telnyx\Handlers\TelnyxHandler;
use Kanvas\Connectors\Telnyx\SmsTransport;
use Kanvas\Connectors\Telnyx\TelnyxInbound;
use Kanvas\Connectors\Twilio\Enums\ConfigurationEnum as TwilioConfigurationEnum;
use Kanvas\Connectors\Twilio\Handlers\TwilioHandlers;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadType;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Actions\ProcessWebhookAttemptAction;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Models\ReceiverWebhookCall;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\Connectors\Traits\HasTelnyxConfiguration;
use Tests\TestCase;

/**
 * Telnyx on the shared pipeline: its texts and its status events arrive on the one communication
 * webhook, and an SMS conversation is the same one whichever provider carries it.
 */
final class TelnyxProviderTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;
    use HasTelnyxConfiguration;

    protected $connectionsToTransact = [null, 'workflow', 'crm', 'social', 'intelligence'];

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config([
            'communication.providers' => [TwilioHandlers::class, TelnyxHandler::class],
            'queue.default' => 'sync',
        ]);

        $company = $this->currentCompany();

        // Agents other suites left on the shared company would each add their number as an account.
        Agent::query()->fromCompany($company)->whereNotNull('sms_config')->update(['sms_config' => null]);

        $this->configureTelnyx($company);

        LeadType::firstOrCreate(
            ['apps_id' => $this->currentApp()->getId(), 'companies_id' => $company->getId(), 'name' => 'Warm'],
            ['description' => 'Warm Lead Type', 'is_active' => true, 'uuid' => Str::uuid()]
        );
    }

    protected function tearDown(): void
    {
        $this->forgetTelnyx($this->currentCompany());

        parent::tearDown();
    }

    public function testTelnyxIsRegisteredAndCarriesSmsAndMms(): void
    {
        $transports = new TransportManager();

        $this->assertSame(TelnyxHandler::class, new ProviderRegistry()->get('telnyx'));
        $this->assertInstanceOf(SmsTransport::class, $transports->for('telnyx', ChannelTypeEnum::SMS));
        $this->assertTrue($transports->supports('telnyx', ChannelTypeEnum::MMS));
        $this->assertFalse($transports->supports('telnyx', ChannelTypeEnum::EMAIL));
        $this->assertFalse(TelnyxHandler::sharesAppReceiver());
    }

    /**
     * An agent number belongs to the provider its `sms_config` names, and one naming none stays on
     * Twilio, so connecting Telnyx moves no agent by itself and no number is set up twice.
     */
    public function testEachAgentNumberIsAnAccountOnTheProviderItNames(): void
    {
        $integration = new IntegrationsCompany([
            'companies_id' => $this->currentCompany()->getId(),
            'apps_id' => $this->currentApp()->getId(),
        ]);
        $integration->setRelation('company', $this->currentCompany());
        $onTelnyx = $this->agentWithNumber('Sofia', ['phone_number' => '+18095550711', 'provider' => 'telnyx']);
        $this->agentWithNumber('Marco', ['phone_number' => '+18095550712']);
        $this->agentWithNumber('Lena', ['phone_number' => '+18095550713', 'provider' => 'twilio']);

        $telnyx = collect(TelnyxHandler::accounts($integration))->keyBy('key');
        $twilio = collect(TwilioHandlers::accounts($integration))->pluck('key')->all();

        $this->assertSame([self::TELNYX_NUMBER, '+18095550711'], $telnyx->keys()->all());
        $this->assertTrue($telnyx[self::TELNYX_NUMBER]->isDefault);
        $this->assertSame(['agent_id' => $onTelnyx->getId()], $telnyx['+18095550711']->attributes);
        $this->assertSame(['+18095550712', '+18095550713'], $twilio);
    }

    /**
     * The company's Twilio number moved to Telnyx with its agent: left on Twilio as the sending
     * number too, a send naming it would take the older Twilio connection.
     */
    public function testASendingNumberAnAgentNamesAnotherProviderForStaysOffTheOldProvider(): void
    {
        $company = $this->currentCompany();
        $integration = new IntegrationsCompany([
            'companies_id' => $company->getId(),
            'apps_id' => $this->currentApp()->getId(),
        ]);
        $integration->setRelation('company', $company);
        $company->set(TwilioConfigurationEnum::TWILIO_FROM_PHONE_NUMBER->value, '+18095550720');

        try {
            $this->agentWithNumber('Marco', ['phone_number' => '+18095550720']);
            $this->assertSame(['+18095550720'], collect(TwilioHandlers::accounts($integration))->pluck('key')->all());

            Agent::query()->fromCompany($company)->update([
                'sms_config' => ['phone_number' => '+18095550720', 'provider' => 'telnyx'],
            ]);

            $this->assertSame([], TwilioHandlers::accounts($integration));
            $this->assertContains(
                '+18095550720',
                collect(TelnyxHandler::accounts($integration))->pluck('key')->all()
            );
        } finally {
            $company->del(TwilioConfigurationEnum::TWILIO_FROM_PHONE_NUMBER->value);
        }
    }

    public function testOnlyARequestSignedWithTheAccountsKeyAndRecentIsAccepted(): void
    {
        $receiver = $this->receiver();
        $payload = $this->telnyxInboundText('msg-sig', '+18095550201', 'Hola');
        $stranger = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());

        $this->assertTrue(ProcessCommunicationWebhookJob::authenticateRequest(
            $this->telnyxSignedRequest($receiver->getUrl(), $payload),
            $receiver
        ));
        $this->assertFalse(ProcessCommunicationWebhookJob::authenticateRequest(
            $this->telnyxSignedRequest($receiver->getUrl(), $payload, secretKey: $stranger),
            $receiver
        ));
        $this->assertFalse(
            ProcessCommunicationWebhookJob::authenticateRequest(
                $this->telnyxSignedRequest($receiver->getUrl(), $payload, timestamp: time() - 600),
                $receiver
            ),
            'a signature older than five minutes is a replay'
        );
    }

    /**
     * The conversation slug is the one Twilio files under, so a company that moves its texts to
     * Telnyx keeps each customer in the conversation they already have.
     */
    public function testAnInboundTextIsFiledOnTheConnectionAndTheNumbersConversation(): void
    {
        $connection = $this->connection('telnyx', self::TELNYX_NUMBER);
        $this->claim($connection);

        $result = $this->deliver($this->telnyxInboundText('msg-in-1', '+18095550202', 'Is it still available?'));

        $message = Message::query()->findOrFail($result[0]['message_id']);
        $channel = Channel::query()->findOrFail($result[0]['channel_id']);

        $this->assertSame('Is it still available?', $message->message['content']);
        $this->assertSame('telnyx-sms', $message->messageType->verb);
        $this->assertSame($connection->getId(), $message->message['communication']['connection_id']);
        $this->assertSame('+18095550202', $message->message['communication']['thread']);
        $this->assertSame('twilio-8095550202', $channel->slug);
        $this->assertInstanceOf(People::class, $message->entity(People::class));
        $this->assertInstanceOf(Lead::class, $message->entity(Lead::class));
        $this->assertEquals(
            new TransportManager()->conversationOf($message),
            new SmsTransport()->conversation($connection, '+18095550202')
        );
    }

    public function testAFinalStatusUpdatesTheLedgerDeliveryOnce(): void
    {
        $delivery = $this->acceptedTelnyxDelivery('msg-out-1');
        $event = $this->statusEvent('msg-out-1', 'delivered');

        $first = $this->processCall($event);
        $second = $this->processCall($event);

        $this->assertSame('Telnyx status recorded on delivery', $first['message']);
        $this->assertSame('Telnyx status already recorded on delivery', $second['message']);
        $this->assertSame(DeliveryStatusEnum::DELIVERED, $delivery->fresh()->status);
        $this->assertNotNull($delivery->fresh()->events_closed_at);
    }

    public function testAFailedStatusCarriesTelnyxsErrorOntoTheDelivery(): void
    {
        $delivery = $this->acceptedTelnyxDelivery('msg-out-2');

        $this->processCall($this->statusEvent('msg-out-2', 'delivery_failed', [
            ['code' => '40002', 'title' => 'Blocked as spam', 'detail' => 'The carrier blocked the message.'],
        ]));

        $this->assertSame(DeliveryStatusEnum::FAILED, $delivery->fresh()->status);
        $this->assertSame('40002', $delivery->fresh()->error_code);
    }

    public function testAStatusForATextNotInTheLedgerIsIgnored(): void
    {
        $this->assertSame(
            'No outbound text on record for this Telnyx message, ignored',
            $this->processCall($this->statusEvent('msg-unknown', 'delivered'))['message']
        );
    }

    public function testTheStatusWebhookIsTheCompanysCommunicationReceiver(): void
    {
        $this->assertNull(TelnyxInbound::statusWebhookUrl($this->currentApp(), $this->currentCompany()));

        $receiver = $this->receiver();

        $this->assertSame(
            $receiver->getUrl(),
            TelnyxInbound::statusWebhookUrl($this->currentApp(), $this->currentCompany())
        );
    }

    private function agentWithNumber(string $name, array $smsConfig): Agent
    {
        return Agent::factory()
            ->withAppId($this->currentApp()->getId())
            ->withCompanyId($this->currentCompany()->getId())
            ->create(['name' => $name, 'sms_config' => $smsConfig]);
    }

    private function acceptedTelnyxDelivery(string $id): Delivery
    {
        $this->defaultSmsConnection('telnyx', self::TELNYX_NUMBER);

        $delivery = $this->communication()
            ->send($this->personWithCellphone('+18095550199'), 'Hello', channels: ['sms'])
            ->delivery(ChannelTypeEnum::SMS);

        $delivery->forceFill([
            'status' => DeliveryStatusEnum::ACCEPTED,
            'external_id' => $id,
            'accepted_at' => now(),
        ])->saveOrFail();

        return $delivery;
    }

    private function statusEvent(string $id, string $status, array $errors = []): array
    {
        return $this->telnyxEvent('message.finalized', [
            'id' => $id,
            'direction' => 'outbound',
            'from' => ['phone_number' => self::TELNYX_NUMBER],
            'to' => [['phone_number' => '+18095550199', 'status' => $status]],
            'errors' => $errors,
        ]);
    }

    private function receiver(): ReceiverWebhook
    {
        return new CommunicationReceivers()->ensure($this->currentApp(), $this->currentCompany(), 'telnyx');
    }

    private function deliver(array $payload): array
    {
        $receiver = $this->receiver();
        $call = new ProcessWebhookAttemptAction($receiver, $this->telnyxSignedRequest($receiver->getUrl(), $payload))
            ->execute();

        return new ProcessCommunicationWebhookJob($call)->handle();
    }

    /**
     * Straight to the job, the way a call already authenticated runs.
     */
    private function processCall(array $payload): array
    {
        $receiver = $this->receiver();

        return new ProcessCommunicationWebhookJob(ReceiverWebhookCall::create([
            'receiver_webhooks_id' => $receiver->getId(),
            'url' => $receiver->getUrl(),
            'headers' => [],
            'payload' => $payload,
        ]))->handle();
    }
}
