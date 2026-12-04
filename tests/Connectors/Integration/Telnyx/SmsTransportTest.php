<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Telnyx;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Kanvas\Communication\Channels\Sms\Rules\BodyLength;
use Kanvas\Communication\Messages\DataTransferObject\Attachment;
use Kanvas\Communication\Messages\DataTransferObject\Content;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Connectors\Telnyx\Enums\ConfigurationEnum;
use Kanvas\Connectors\Telnyx\Handlers\TelnyxHandler;
use Kanvas\Connectors\Telnyx\SmsTransport;
use Kanvas\Guild\Customers\Enums\ContactValidationStatusEnum;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\Connectors\Traits\HasTelnyxConfiguration;
use Tests\TestCase;

final class SmsTransportTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;
    use HasTelnyxConfiguration;

    protected $connectionsToTransact = [null, 'workflow', 'crm', 'social'];

    private const string MESSAGES_URL = 'https://api.telnyx.com/v2/messages';

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['communication.providers' => [TelnyxHandler::class], 'queue.default' => 'sync']);
        $this->configureTelnyx($this->currentCompany());
    }

    protected function tearDown(): void
    {
        $this->forgetTelnyx($this->currentCompany());

        parent::tearDown();
    }

    public function testATextLeavesFromTheConnectionsNumberWithTheAccountsKey(): void
    {
        Http::fake([self::MESSAGES_URL => Http::response(['data' => [
            'id' => 'msg-100',
            'to' => [['phone_number' => '+18095550199', 'status' => 'queued']],
        ]])]);

        $result = new SmsTransport()->send($this->queuedDelivery(), Content::text('Hello'));

        $this->assertSame(DeliveryStatusEnum::ACCEPTED, $result->status);
        $this->assertSame('msg-100', $result->externalId);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::MESSAGES_URL
            && $request->hasHeader('Authorization', 'Bearer ' . self::TELNYX_API_KEY)
            && $request->data() === ['from' => self::TELNYX_NUMBER, 'to' => '+18095550199', 'text' => 'Hello']);
    }

    public function testMediaGoesAsMediaUrlsCappedAtTen(): void
    {
        Http::fake([self::MESSAGES_URL => Http::response(['data' => ['id' => 'msg-101']])]);
        $content = Content::text('Photos')->withAttachments(array_map(
            fn (int $i): Attachment => new Attachment('https://cdn.example.com/' . $i . '.jpg'),
            range(1, 12)
        ));

        $result = new SmsTransport()->send($this->queuedDelivery(), $content);

        $this->assertSame(['attachments_truncated'], $result->warnings);
        Http::assertSent(fn (Request $request): bool => count($request->data()['media_urls']) === 10);
    }

    /**
     * 40300: the recipient texted STOP, Telnyx blocked them itself, and we may not have heard of it.
     */
    public function testARecipientBlockedByStopIsAnOptOut(): void
    {
        Http::fake([self::MESSAGES_URL => Http::response(['errors' => [[
            'code' => '40300',
            'title' => 'Blocked due to STOP message',
            'detail' => 'The recipient opted out.',
        ]]], 422)]);

        $result = new SmsTransport()->send($this->queuedDelivery(), Content::text('Hello'));

        $this->assertSame(DeliveryStatusEnum::FAILED, $result->status);
        $this->assertSame('40300', $result->errorCode);
        $this->assertTrue($result->recipientOptedOut);
    }

    public function testAnyOtherRefusalFailsWithTelnyxsCode(): void
    {
        Http::fake([self::MESSAGES_URL => Http::response(['errors' => [[
            'code' => '40310',
            'title' => "Invalid 'to' address",
        ]]], 400)]);

        $result = new SmsTransport()->send($this->queuedDelivery(), Content::text('Hello'));

        $this->assertSame('40310', $result->errorCode);
        $this->assertFalse($result->recipientOptedOut);
    }

    /**
     * Telnyx may have taken it: the outcome is unknown, never a failure that could be sent again.
     */
    public function testATimeoutIsLeftToBubble(): void
    {
        Http::fake([self::MESSAGES_URL => fn () => throw new ConnectionException('timed out')]);

        $this->expectException(ConnectionException::class);

        new SmsTransport()->send($this->queuedDelivery(), Content::text('Hello'));
    }

    public function testANumberMarkedInvalidIsNotTexted(): void
    {
        Http::fake();
        $delivery = $this->queuedDelivery();
        $delivery->request->people->contacts()->update([
            'validation_status' => ContactValidationStatusEnum::INVALID->value,
        ]);

        $result = new SmsTransport()->send($delivery, Content::text('Hello'));

        $this->assertSame('undeliverable_number', $result->errorCode);
        Http::assertNothingSent();
    }

    public function testATextThatCannotLeaveIsRefusedBeforeTelnyxIsCalled(): void
    {
        Http::fake();
        $delivery = $this->queuedDelivery();
        $overTheLimit = Content::text(str_repeat('a', BodyLength::CARRIER_SAFE_LIMIT + 1));

        $tooLong = new SmsTransport()->send($delivery, $overTheLimit);
        $delivery->to_address = self::TELNYX_NUMBER;
        $toItself = new SmsTransport()->send($delivery, Content::text('Hello'));

        $this->assertSame('content_too_long', $tooLong->errorCode);
        $this->assertSame('same_number', $toItself->errorCode);
        Http::assertNothingSent();
    }

    public function testWithoutAnApiKeyNothingIsSent(): void
    {
        Http::fake();
        $delivery = $this->queuedDelivery();
        $this->currentCompany()->del(ConfigurationEnum::API_KEY->value);

        $result = new SmsTransport()->send($delivery, Content::text('Hello'));

        $this->assertSame('missing_credentials', $result->errorCode);
        Http::assertNothingSent();
    }

    public function testLookupReadsTheRecipientsStatus(): void
    {
        Http::fake([self::MESSAGES_URL . '/msg-102' => Http::response(['data' => [
            'id' => 'msg-102',
            'to' => [['phone_number' => '+18095550199', 'status' => 'delivery_failed']],
            'errors' => [['code' => '40002', 'title' => 'Blocked as spam']],
        ]])]);
        $delivery = $this->queuedDelivery();
        $delivery->forceFill(['external_id' => 'msg-102'])->saveOrFail();

        $result = new SmsTransport()->lookup($delivery);

        $this->assertSame(DeliveryStatusEnum::FAILED, $result->status);
        $this->assertSame('delivery_failed', $result->providerStatus);
        $this->assertSame('40002', $result->errorCode);
    }

    private function queuedDelivery(): Delivery
    {
        $this->defaultSmsConnection('telnyx', self::TELNYX_NUMBER);

        return $this->communication()
            ->send($this->personWithCellphone('+18095550199'), 'Hello', channels: ['sms'])
            ->delivery(ChannelTypeEnum::SMS);
    }
}
