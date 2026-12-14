<?php

declare(strict_types=1);

namespace Tests\Communication;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Communication\Messages\DataTransferObject\TransportResult;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Social\Messages\Models\Message;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\Communication\Fixtures\FakeTransport;
use Tests\TestCase;

final class CommunicationGraphQLTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'crm', 'social'];

    private FakeTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = $this->useFakeProvider();
    }

    public function testConnectionsAreListedWithTheirChannelsAndState(): void
    {
        $this->defaultSmsConnection(number: '+18095550500');

        $this->graphQL('
            query { communicationConnections(channel: "sms") { account_key provider channels setup_status enabled } }
        ')->assertJson(['data' => ['communicationConnections' => [[
            'account_key' => '+18095550500',
            'provider' => 'fake',
            'channels' => ['sms'],
            'setup_status' => 'ready',
            'enabled' => true,
        ]]]]);
    }

    public function testSendAndReadTheOperationBack(): void
    {
        $this->defaultSmsConnection();
        $person = $this->personWithCellphone('+18095550501');

        $sent = $this->graphQL('
            mutation ($input: CommunicationSendInput!) {
                communicationSend(input: $input) { id status deliveries { channel status to_address } }
            }
        ', ['input' => [
            'people_id' => $person->getId(),
            'content' => ['text' => 'Your order shipped'],
            'channels' => ['sms'],
            'idempotency_key' => 'order:1',
        ]])->assertSuccessful()->json('data.communicationSend');

        $this->assertSame('+18095550501', $sent['deliveries'][0]['to_address']);

        $this->graphQL('query ($id: ID!) { communicationOperation(id: $id) { id deliveries { status } } }', ['id' => $sent['id']])
            ->assertJson(['data' => ['communicationOperation' => ['id' => $sent['id']]]]);
    }

    /**
     * The inbox sends through this mutation, and reads who wrote a message off the message.
     */
    public function testAMessageAPersonSendsIsFiledOnceAsTheirs(): void
    {
        $this->defaultSmsConnection();
        $person = $this->personWithCellphone('+18095550502');
        $send = fn (): array => $this->graphQL('
            mutation ($input: CommunicationSendInput!) { communicationSend(input: $input) { id } }
        ', ['input' => [
            'people_id' => $person->getId(),
            'content' => ['text' => 'hola'],
            'channels' => ['sms'],
            'idempotency_key' => 'inbox-reply:1',
        ]])->assertSuccessful()->json('data.communicationSend');

        $sent = $send();
        $this->assertSame($sent['id'], $send()['id'], 'a retry with the same key is the same send');

        $message = Message::getById(Delivery::query()->where('request_id', $sent['id'])->sole()->message_id);

        $this->assertCount(1, $this->transport->sent);
        $this->assertTrue($message->message['from_me']);
        $this->assertTrue($message->isFromHuman());
        $this->assertSame(auth()->user()->getId(), (int) $message->users_id);
    }

    public function testOnlyAFailedDeliveryIsRetried(): void
    {
        $this->defaultSmsConnection();
        $this->transport->sendResult = TransportResult::failed('30003', 'Unreachable destination handset');

        $operation = $this->communication()->send(
            $this->personWithCellphone(),
            'Hello',
            channels: ['sms'],
            sync: true
        );
        $this->transport->sendResult = null;

        $this->graphQL('mutation ($id: ID!) { communicationRetryDelivery(id: $id) { attempts } }', [
            'id' => $operation->deliveries()->first()->getId(),
        ])->assertJson(['data' => ['communicationRetryDelivery' => ['attempts' => 2]]]);
    }

    public function testSwitchingAConnectionOff(): void
    {
        $this->actAsAdmin();

        $connection = $this->defaultSmsConnection();

        $this->graphQL('
            mutation ($id: ID!) { communicationConnectionEnabled(id: $id, enabled: false) { enabled } }
        ', ['id' => $connection->getId()])
            ->assertJson(['data' => ['communicationConnectionEnabled' => ['enabled' => false]]]);

        $this->assertFalse($connection->fresh()->enabled);
    }

    /**
     * How a company with two SMS providers moves its new texts from one to the other.
     */
    public function testMakingAConnectionTheDefaultMovesNewSendsToIt(): void
    {
        $this->actAsAdmin();

        $this->defaultSmsConnection(number: '+18095550600');
        $other = $this->connection('fake', '+18095550601');
        $makeDefault = fn (int $id) => $this->graphQL('
            mutation ($id: ID!) { communicationConnectionDefault(id: $id) { account_key default_for } }
        ', ['id' => $id]);

        $makeDefault($other->getId())->assertJson(['data' => ['communicationConnectionDefault' => [
            'account_key' => '+18095550601',
            'default_for' => ['email', 'sms'],
        ]]]);

        $this->communication()->send($this->personWithCellphone(), 'Hello', channels: ['sms'], sync: true);
        $this->assertSame(
            '+18095550601',
            Delivery::query()->findOrFail($this->transport->sent[0]['delivery_id'])->connection->account_key
        );

        $other->forceFill(['enabled' => false])->saveOrFail();
        $makeDefault($other->getId())
            ->assertGraphQLErrorMessage('This connection cannot send right now (connection_disabled).');
    }

    /**
     * The connection switches are admin-only; the suite's user is not one in every environment.
     */
    private function actAsAdmin(): void
    {
        Bouncer::scope()->to(RolesEnums::getScope($this->currentApp()));
        Bouncer::assign(RolesEnums::ADMIN->value)->to(auth()->user());
        Bouncer::refresh();
    }
}
