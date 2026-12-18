<?php

declare(strict_types=1);

namespace Tests\Communication\Messages;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Communication\Communication;
use Kanvas\Communication\Messages\Actions\LinkDeliveryMessageAction;
use Kanvas\Communication\Messages\Actions\RecordDeliveryEventAction;
use Kanvas\Communication\Messages\DataTransferObject\TransportResult;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Connectors\Twilio\Enums\ConfigurationEnum as TwilioConfigurationEnum;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Leads\Actions\Communication\SendMessageToLeadAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\LeadMessageLedgerService;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Ledger\Models\Event as LedgerEvent;
use Kanvas\Social\Messages\Models\Message;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\Communication\Fixtures\FakeTransport;
use Tests\TestCase;

/**
 * A text to a lead leaves through the company's connection and is recorded on the delivery ledger;
 * a company with no number connected does not text.
 */
final class LeadSmsThroughCommunicationTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'crm', 'social', 'intelligence'];

    private const string COMPANY_NUMBER = '+18095550800';
    private const string CUSTOMER = '+18095550801';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = $this->useFakeProvider();
        $company = $this->currentCompany();
        $company->set(TwilioConfigurationEnum::TWILIO_ACCOUNT_SID->value, 'ACtest');
        $company->set(TwilioConfigurationEnum::TWILIO_AUTH_TOKEN->value, 'token');
        $company->set(TwilioConfigurationEnum::TWILIO_FROM_PHONE_NUMBER->value, self::COMPANY_NUMBER);
    }

    /**
     * Company settings outlive the test transaction (Redis and the ecosystem connection).
     */
    protected function tearDown(): void
    {
        $company = $this->currentCompany();
        $company->del(TwilioConfigurationEnum::TWILIO_ACCOUNT_SID->value);
        $company->del(TwilioConfigurationEnum::TWILIO_AUTH_TOKEN->value);
        $company->del(TwilioConfigurationEnum::TWILIO_FROM_PHONE_NUMBER->value);

        parent::tearDown();
    }

    public function testATextLeavesThroughTheConnectionAndIsOnTheLedgerOnly(): void
    {
        $connection = $this->defaultSmsConnection(number: self::COMPANY_NUMBER);
        $lead = $this->lead();

        $result = $this->action($lead)->execute('sms', 'Your car is ready');

        $delivery = Delivery::query()->where('connection_id', $connection->getId())->sole();

        $this->assertSame(DeliveryStatusEnum::ACCEPTED, $delivery->status);
        $this->assertSame(self::CUSTOMER, $delivery->to_address);
        $this->assertSame('Your car is ready', $this->transport->sent[0]['text']);
        $this->assertSame('FAKE-1', $result['provider_message_id']);
        $this->assertSame('FAKE-1', $result['messages'][0]['sid']);
        $this->assertSame($delivery->request_id, $result['operation_id']);
        $this->assertNull($delivery->message_id, 'the caller files the message');
        $this->assertSame($lead->getId(), (int) $delivery->request->leads_id, 'reported under its lead');
    }

    public function testTheCallersMessageIsLinkedToTheDelivery(): void
    {
        $connection = $this->defaultSmsConnection(number: self::COMPANY_NUMBER);
        $lead = $this->lead();
        $result = $this->action($lead)->execute('sms', 'Your car is ready');
        $message = $this->fileInConversation(
            $this->conversationChannel($lead),
            $lead,
            'twilio-sms',
            ['content' => 'Your car is ready', 'from_me' => true]
        );

        new LinkDeliveryMessageAction($message)->execute($result);

        $delivery = Delivery::query()->where('connection_id', $connection->getId())->sole();

        $this->assertSame($message->getId(), (int) $delivery->message_id);
        $this->assertSame('FAKE-1', Message::query()->findOrFail($message->getId())->message['delivery']['message_sid'] ?? null);
    }

    /**
     * The send is on the lead's ledger once its message is linked, not when the provider took it:
     * until then there is no message to name.
     */
    public function testALinkedTextIsOnTheLeadsLedgerOnceWhateverTheProviderReportsLater(): void
    {
        $connection = $this->defaultSmsConnection(number: self::COMPANY_NUMBER);
        $lead = $this->lead();
        $result = $this->action($lead)->execute('sms', 'Your car is ready');

        $this->assertSame([], $this->ledger($lead));

        $message = $this->fileInConversation(
            $this->conversationChannel($lead),
            $lead,
            'twilio-sms',
            ['content' => 'Your car is ready', 'from_me' => true]
        );
        new LinkDeliveryMessageAction($message)->execute($result);

        $delivery = Delivery::query()->where('connection_id', $connection->getId())->sole();
        new RecordDeliveryEventAction($delivery, DeliveryStatusEnum::DELIVERED, 'delivered')->execute();

        $events = $this->ledger($lead);

        $this->assertSame([LeadMessageLedgerService::SENT], array_column($events, 'event_type'));
        $this->assertSame($message->getId(), $events[0]['payload']['message_id']);
        $this->assertSame($delivery->getId(), $events[0]['payload']['delivery_id']);
        $this->assertSame('sms', $events[0]['payload']['channel']);
    }

    public function testAnAgentsTextNamesTheAgentOnTheLedger(): void
    {
        $this->defaultSmsConnection(number: self::COMPANY_NUMBER);
        $agent = Agent::factory()
            ->withAppId($this->currentApp()->getId())
            ->withCompanyId($this->currentCompany()->getId())
            ->create();
        $lead = $this->lead();
        $result = $this->action($lead)->execute('sms', 'Hi from Sofia', fromAgent: $agent);
        $message = $this->fileInConversation(
            $this->conversationChannel($lead),
            $lead,
            'twilio-sms',
            ['content' => 'Hi from Sofia', 'from_me' => true]
        );

        new LinkDeliveryMessageAction($message)->execute($result);

        $event = $this->ledger($lead)[0];

        $this->assertSame('agent', $event['payload']['sender_type']);
        $this->assertSame($agent->getId(), $event['payload']['by_agent_id']);
        $this->assertSame('Agent', $event['actor_type']);
        $this->assertSame($agent->getId(), $event['actor_id']);
    }

    public function testATextTheProviderLaterFailsIsADeliveryFailureOnTheLedger(): void
    {
        $connection = $this->defaultSmsConnection(number: self::COMPANY_NUMBER);
        $lead = $this->lead();
        $result = $this->action($lead)->execute('sms', 'Your car is ready');
        $message = $this->fileInConversation(
            $this->conversationChannel($lead),
            $lead,
            'twilio-sms',
            ['content' => 'Your car is ready', 'from_me' => true]
        );
        new LinkDeliveryMessageAction($message)->execute($result);

        $delivery = Delivery::query()->where('connection_id', $connection->getId())->sole();
        new RecordDeliveryEventAction(
            delivery: $delivery,
            status: DeliveryStatusEnum::FAILED,
            providerStatus: 'undelivered',
            errorCode: '30003',
            error: 'Unreachable destination handset',
        )->execute();

        $events = $this->ledger($lead);

        $this->assertSame(
            [LeadMessageLedgerService::SENT, LeadMessageLedgerService::DELIVERY_FAILED],
            array_column($events, 'event_type')
        );
        $this->assertSame('30003', $events[1]['payload']['error_code']);
        $this->assertSame($message->getId(), $events[1]['payload']['message_id']);
        $this->assertSame('error', $events[1]['status']);
    }

    public function testATextTheProviderRefusesIsADeliveryFailureAndNeverASend(): void
    {
        $this->transport->sendResult = TransportResult::failed('21211', 'Invalid number');
        $this->defaultSmsConnection(number: self::COMPANY_NUMBER);
        $lead = $this->lead();

        $this->action($lead)->execute('sms', 'Your car is ready');

        $events = $this->ledger($lead);

        $this->assertSame([LeadMessageLedgerService::DELIVERY_FAILED], array_column($events, 'event_type'));
        $this->assertSame('21211', $events[0]['payload']['error_code']);
    }

    public function testAnAgentsTextLeavesFromTheNumberTheAgentOwns(): void
    {
        $this->defaultSmsConnection(number: self::COMPANY_NUMBER);
        $agentNumber = '+18095550802';
        $agent = Agent::factory()
            ->withAppId($this->currentApp()->getId())
            ->withCompanyId($this->currentCompany()->getId())
            ->create(['sms_config' => ['phone_number' => $agentNumber]]);
        $owned = $this->connection('fake', $agentNumber);
        $owned->forceFill(['config' => ['agent_id' => $agent->getId()]])->saveOrFail();

        $this->action($this->lead())->execute('sms', 'Hi from Sofia', fromAgent: $agent);

        $this->assertTrue(Delivery::query()->where('connection_id', $owned->getId())->exists());
    }

    public function testACompanyWithNoNumberConnectedDoesNotText(): void
    {
        $result = $this->action($this->lead())->execute('sms', 'Your car is ready');

        $this->assertFalse($result['success']);
        $this->assertSame('The company has no number connected to send texts from', $result['error']);
        $this->assertSame([], $this->transport->sent);
    }

    /**
     * A rule or a caller can carry a number the company no longer has; the text still goes out.
     */
    public function testANamedNumberThatIsNotAConnectionFallsBackToTheDefault(): void
    {
        $connection = $this->defaultSmsConnection(number: self::COMPANY_NUMBER);

        $this->action($this->lead())->execute('sms', 'Your car is ready', '+18095559999');

        $this->assertTrue(Delivery::query()->where('connection_id', $connection->getId())->exists());
    }

    public function testARecipientWhoUnsubscribedWithTheCarrierIsReportedAsOptedOut(): void
    {
        $this->transport->sendResult = TransportResult::failed('21610', 'opted_out: unsubscribed', recipientOptedOut: true);
        $this->defaultSmsConnection(number: self::COMPANY_NUMBER);

        $result = $this->action($this->lead())->execute('sms', 'Your car is ready');

        $this->assertFalse($result['success']);
        $this->assertTrue($result['opted_out']);
        $this->assertSame('21610', $result['provider_error_code']);
        $this->assertSame('opted_out', $result['classification']);
    }

    /**
     * The one text a person who asked not to be contacted still gets, and it is tagged as such.
     */
    public function testTheOptOutConfirmationReachesAPersonWhoAskedNotToBeContacted(): void
    {
        $connection = $this->defaultSmsConnection(number: self::COMPANY_NUMBER);
        $lead = $this->lead();
        $lead->people->set(ConsentConfigurationEnum::DO_NOT_CONTACT->value, true);

        $refused = $this->action($lead)->execute('sms', 'Your car is ready');
        $this->assertFalse($refused['success']);
        $this->assertSame([], $this->transport->sent);

        $result = $this->action($lead)->allowOptOutConfirmation()->execute('sms', 'You have been unsubscribed.');

        $delivery = Delivery::query()->where('connection_id', $connection->getId())->latest('id')->firstOrFail();

        $this->assertSame('FAKE-1', $result['provider_message_id']);
        $this->assertSame(DeliveryStatusEnum::ACCEPTED, $delivery->status);
        $this->assertSame(Communication::OPT_OUT_CONFIRMATION, $delivery->request->tag);
    }

    public function testAMissingPersonIsAValidationFailureOnEveryChannel(): void
    {
        $lead = $this->lead();
        $lead->setRelation('people', null);

        foreach (['sms', 'whatsapp', 'email'] as $channel) {
            $result = $this->action($lead)->execute($channel, 'Hello');

            $this->assertFalse($result['success']);
            $this->assertSame('validation_failed', $result['classification']);
            $this->assertFalse($result['retryable']);
        }

        $this->assertSame([], $this->transport->sent);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ledger(Lead $lead): array
    {
        return LedgerEvent::query()
            ->where('source_entity_type', Lead::class)
            ->where('source_entity_id', $lead->getId())
            ->where('event_type', 'like', 'lead.message.%')
            ->orderBy('id')
            ->get()
            ->toArray();
    }

    private function lead(): Lead
    {
        return $this->leadOf($this->personWithCellphone(self::CUSTOMER));
    }

    private function action(Lead $lead): SendMessageToLeadAction
    {
        return new SendMessageToLeadAction($lead);
    }
}
