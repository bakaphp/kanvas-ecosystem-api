<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Twilio;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Kanvas\Communication\Connections\Services\CommunicationReceivers;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Twilio\Actions\RecordStatusCallbackAction;
use Kanvas\Connectors\Twilio\Enums\ConfigurationEnum;
use Kanvas\Connectors\Twilio\Handlers\TwilioHandlers;
use Kanvas\Connectors\Twilio\Services\NotificationSmsGuardService;
use Kanvas\Notifications\Channels\TwilioSmsChannel;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\TestCase;
use Twilio\Exceptions\RestException;
use Twilio\Exceptions\TwilioException;
use Twilio\Rest\Client as TwilioClient;

/**
 * A notification text is the one text that does not go through `SmsTransport`: it is held to the
 * same Lookup rule, and remembers what it learns about a number in cache.
 */
final class TwilioSmsChannelTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'crm', 'social'];

    private const string OUR_NUMBER = '+18095550100';

    private MockInterface $messages;

    private object $line;

    private ?TwilioException $lookupFailure = null;

    private int $lookups = 0;

    private string $to;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['communication.providers' => [TwilioHandlers::class]]);

        $this->messages = Mockery::mock();
        $this->line = self::line(['type' => 'mobile']);
        // The verdict is cached by number, so each test texts one no other test has asked about.
        $this->to = '+1829' . random_int(2000000, 9999999);
        $this->currentCompany()->set(ConfigurationEnum::TWILIO_FROM_PHONE_NUMBER->value, self::OUR_NUMBER);
    }

    /**
     * Company settings outlive the test transaction (Redis and the ecosystem connection).
     */
    protected function tearDown(): void
    {
        $this->currentCompany()->del(ConfigurationEnum::TWILIO_FROM_PHONE_NUMBER->value);

        parent::tearDown();
    }

    public function testAMobileIsTextedWithoutAStatusCallbackWhileTheCompanyHasNoReceiver(): void
    {
        $this->messages->shouldReceive('create')
            ->once()
            ->with($this->to, ['from' => self::OUR_NUMBER, 'body' => 'A lead needs you']);

        $this->notify();

        $this->assertSame(1, $this->lookups);
    }

    public function testAMobileIsTextedWithTheCompanysReceiverAsStatusCallback(): void
    {
        $receiver = $this->receiver();
        $this->messages->shouldReceive('create')
            ->once()
            ->with(
                $this->to,
                ['from' => self::OUR_NUMBER, 'body' => 'A lead needs you', 'statusCallback' => $receiver->getUrl()]
            );

        $this->notify();
    }

    #[DataProvider('linesThatAreNotTexted')]
    public function testALineThatCannotTakeATextIsSkippedWithoutThrowing(object $line): void
    {
        $this->line = $line;
        $this->messages->shouldNotReceive('create');

        $this->notify();

        $this->assertSame(1, $this->lookups);
    }

    public static function linesThatAreNotTexted(): array
    {
        return [
            'landline' => [self::line(['type' => 'landline'])],
            'unknown type' => [self::line([])],
            'VoIP on an unknown carrier' => [self::line(['type' => 'nonFixedVoip', 'carrier_name' => 'Some VoIP Co'])],
            'invalid' => [(object) ['valid' => false, 'lineTypeIntelligence' => [], 'lineStatus' => []]],
            'inactive' => [self::line(['type' => 'mobile'], 'inactive')],
        ];
    }

    public function testAVoipNumberOnACarrierKnownToCarryTextsIsTexted(): void
    {
        $this->line = self::line(['type' => 'nonFixedVoip', 'carrier_name' => 'Bandwidth.com CLEC, LLC - IL']);
        $this->messages->shouldReceive('create')->once();

        $this->notify();
    }

    public function testASecondNotificationToTheSameNumberIsNotLookedUpAgain(): void
    {
        $this->messages->shouldReceive('create')->twice();

        $this->notify();
        // The same number as the user typed it: the verdict is kept by E.164.
        $this->notify(substr($this->to, 2));

        $this->assertSame(1, $this->lookups);
    }

    /**
     * A phone that was off at the first hand-off must not lose a month of them, in every company.
     */
    #[DataProvider('refusalsThatMayNotLast')]
    public function testARefusalThatMayNotLastIsAskedAgainOnTheNextNotification(object $line): void
    {
        $this->line = $line;
        $this->messages->shouldReceive('create')->once();

        $this->notify();

        $this->line = self::line(['type' => 'mobile']);
        $this->notify();

        $this->assertSame(2, $this->lookups);
    }

    public static function refusalsThatMayNotLast(): array
    {
        return [
            'unreachable' => [self::line(['type' => 'mobile'], 'unreachable')],
            'inactive' => [self::line(['type' => 'mobile'], 'inactive')],
            'no line type' => [self::line([])],
            'lookup error inside the answer' => [self::line(['error_code' => 60601])],
        ];
    }

    public function testALandlineIsRememberedAndNotLookedUpAgain(): void
    {
        $this->line = self::line(['type' => 'landline']);
        $this->messages->shouldNotReceive('create');

        $this->notify();
        $this->notify();

        $this->assertSame(1, $this->lookups);
    }

    #[DataProvider('cachedValuesThatAreNotAVerdict')]
    public function testACachedValueThatIsNotAVerdictIsLookedUpAgainWithoutThrowing(mixed $cached): void
    {
        Cache::put('twilio:sms-line-verdict:' . $this->to, $cached, 60);
        $this->messages->shouldReceive('create')->once();

        $this->notify();

        $this->assertSame(1, $this->lookups);
    }

    public static function cachedValuesThatAreNotAVerdict(): array
    {
        return [
            'another shape' => [['foo' => 'bar']],
            'a code that is not text' => [['code' => 1]],
            'not an array' => ['not_mobile'],
        ];
    }

    public function testALookupThatFailsMeansNoTextAndIsNotRemembered(): void
    {
        $this->lookupFailure = new RestException('Service unavailable', 20500, 503);
        $this->messages->shouldReceive('create')->once();

        $this->notify();

        $this->lookupFailure = null;
        $this->notify();

        $this->assertSame(2, $this->lookups);
    }

    public function testTheSendingNumberIsNotTextedNorLookedUp(): void
    {
        $this->messages->shouldNotReceive('create');

        $this->notify('(809) 555-0100');

        $this->assertSame(0, $this->lookups);
    }

    public function testACarrierFailureOnANotificationTextBlocksTheNumberForTheCompany(): void
    {
        $this->messages->shouldReceive('create')->once();
        $this->notify();

        $result = new RecordStatusCallbackAction($this->receiver(), [
            'MessageSid' => 'SM-notification-' . uniqid(),
            'MessageStatus' => 'undelivered',
            'ErrorCode' => '30006',
            'To' => $this->to,
        ])->execute();

        $this->assertSame('No outbound text on record for this MessageSid, ignored', $result['message']);
        $this->assertTrue($result['destination_blocked']);

        $this->notify();

        $this->assertSame(
            NotificationSmsGuardService::BLOCKED_NUMBER,
            $this->guard()->refusalFor($this->currentCompany(), self::OUR_NUMBER, $this->to)
        );
        $this->assertNull(
            $this->guard()->refusalFor($this->otherCompany(), self::OUR_NUMBER, $this->to),
            'one company\'s failure says nothing about another company\'s route to the number'
        );
    }

    public function testAReceiptThatIsNotACarrierFailureBlocksNothing(): void
    {
        $this->messages->shouldReceive('create')->twice();
        $this->notify();

        $result = new RecordStatusCallbackAction($this->receiver(), [
            'MessageSid' => 'SM-notification-' . uniqid(),
            'MessageStatus' => 'undelivered',
            'ErrorCode' => '30007',
            'To' => $this->to,
        ])->execute();

        $this->assertFalse($result['destination_blocked']);

        $this->notify();
    }

    public function testACarrierFailureOnALedgerTextIsRecordedOnItsDeliveryAndBlocksNoNotification(): void
    {
        $this->defaultSmsConnection('twilio', self::OUR_NUMBER);
        $person = $this->personWithCellphone($this->to);
        $delivery = $this->communication()->send($person, 'Hello', channels: ['sms'])->delivery(ChannelTypeEnum::SMS);
        $delivery->forceFill([
            'status' => DeliveryStatusEnum::ACCEPTED,
            'external_id' => 'SM-ledger-30006',
            'accepted_at' => now(),
        ])->saveOrFail();

        $result = new RecordStatusCallbackAction($this->receiver(), [
            'MessageSid' => 'SM-ledger-30006',
            'MessageStatus' => 'undelivered',
            'ErrorCode' => '30006',
            'To' => $this->to,
        ])->execute();

        $this->assertSame('Twilio status recorded on delivery', $result['message']);
        $this->assertSame($delivery->getId(), $result['delivery_id']);
        $this->assertArrayNotHasKey('destination_blocked', $result);
        $this->assertSame(DeliveryStatusEnum::FAILED, $delivery->fresh()->status);
        $this->assertTrue($person->fresh()->isPhoneUndeliverable($this->to));
        $this->assertNull($this->guard()->refusalFor($this->currentCompany(), self::OUR_NUMBER, $this->to));
    }

    public function testARecipientTwilioUnsubscribedIsBlockedAndTheRefusalIsLoggedNotThrown(): void
    {
        $this->messages->shouldReceive('create')
            ->once()
            ->andThrow(new RestException('Attempt to send to unsubscribed recipient', 21610, 400));

        $this->notify();
        $this->notify();
    }

    public function testARefusalThatIsNotABadRequestStillThrows(): void
    {
        $this->messages->shouldReceive('create')->once()->andThrow(new RestException('Authenticate', 20003, 401));

        $this->expectException(RestException::class);

        $this->notify();
    }

    public function testTheLookupAsksTwilioForTheLineTypeAndStatusOfTheE164Number(): void
    {
        $number = Mockery::mock();
        $number->shouldReceive('fetch')
            ->once()
            ->with(['fields' => 'line_type_intelligence,line_status'])
            ->andReturn($this->line);
        $v2 = Mockery::mock();
        $v2->shouldReceive('phoneNumbers')->once()->with($this->to)->andReturn($number);
        $client = Mockery::mock(TwilioClient::class);
        $client->lookups = (object) ['v2' => $v2];

        $refusal = new NotificationSmsGuardService($client)->refusalFor(
            $this->currentCompany(),
            self::OUR_NUMBER,
            substr($this->to, 2)
        );

        $this->assertNull($refusal);
    }

    private static function line(array $intelligence, string $status = 'active'): object
    {
        return (object) [
            'valid' => true,
            'lineTypeIntelligence' => $intelligence,
            'lineStatus' => ['status' => $status],
        ];
    }

    private function receiver(): ReceiverWebhook
    {
        return new CommunicationReceivers()->ensure($this->currentApp(), $this->currentCompany(), 'twilio');
    }

    private function notify(?string $to = null): void
    {
        $client = Mockery::mock(TwilioClient::class);
        $client->messages = $this->messages;

        $channel = new class ($client, $this->guard()) extends TwilioSmsChannel {
            public function __construct(
                private readonly TwilioClient $twilio,
                private readonly NotificationSmsGuardService $fakeGuard
            ) {
            }

            protected function client(Companies $company): TwilioClient
            {
                return $this->twilio;
            }

            protected function guard(TwilioClient $client): NotificationSmsGuardService
            {
                return $this->fakeGuard;
            }
        };

        $channel->send(new AnonymousNotifiable(), new class ([
            'user_id' => null,
            'phone' => $to ?? $this->to,
            'content' => 'A lead needs you',
            'app' => $this->currentApp(),
            'company' => $this->currentCompany(),
        ]) extends Notification {
            public function __construct(
                private readonly array $sms
            ) {
            }

            public function toSms(object $notifiable): array
            {
                return $this->sms;
            }
        });
    }

    private function guard(): NotificationSmsGuardService
    {
        return new class (Mockery::mock(TwilioClient::class), $this) extends NotificationSmsGuardService {
            public function __construct(
                TwilioClient $client,
                private readonly TwilioSmsChannelTest $test
            ) {
                parent::__construct($client);
            }

            protected function lineOf(string $number): object
            {
                return $this->test->lookedUp();
            }
        };
    }

    /**
     * What the faked Lookup answers, counted so a test can tell a cached verdict from a new one.
     */
    public function lookedUp(): object
    {
        $this->lookups++;

        if ($this->lookupFailure !== null) {
            throw $this->lookupFailure;
        }

        return $this->line;
    }
}
