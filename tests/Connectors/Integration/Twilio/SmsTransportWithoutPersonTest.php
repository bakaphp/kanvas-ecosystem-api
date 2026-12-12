<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Twilio;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Kanvas\Communication\Connections\Services\CommunicationReceivers;
use Kanvas\Communication\Messages\Actions\DispatchDeliveryAction;
use Kanvas\Communication\Messages\Actions\RetryDeliveryAction;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Connectors\Twilio\Actions\RecordStatusCallbackAction;
use Kanvas\Connectors\Twilio\LineVerdict;
use Kanvas\Connectors\Twilio\Services\LineMemoryService;
use Kanvas\Connectors\Twilio\SmsTransport;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\Connectors\Integration\Twilio\Concerns\FakesTwilioSmsTransport;
use Tests\TestCase;
use Twilio\Exceptions\RestException;
use Twilio\Exceptions\TwilioException;
use Twilio\Rest\Client as TwilioClient;

/**
 * A text to a number that is no person's, which is what a notification to a colleague is: it is
 * held to the same Lookup rule as a customer's, and what is learned about the number is remembered
 * in cache, since there is no contact to mark.
 */
final class SmsTransportWithoutPersonTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;
    use FakesTwilioSmsTransport;

    protected $connectionsToTransact = [null, 'ecosystem', 'workflow', 'crm', 'social'];

    private const string OUR_NUMBER = '+18095550100';

    private const string TYPED_NUMBER = '+18295550142';

    private MockInterface $messages;

    private object $line;

    private ?TwilioException $lookupFailure = null;

    /** @var array<int, string> */
    private array $lookedUp = [];

    private string $to;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->messages = Mockery::mock();
        $this->line = self::line(['type' => 'mobile']);
        // The verdict is kept by number, so each test texts one no other test has asked about.
        $this->to = '+1829' . random_int(2000000, 9999999);

        $this->defaultSmsConnection('twilio', self::OUR_NUMBER);
        $this->fakeTwilioSmsTransport($this->messages, function (string $number): object {
            $this->lookedUp[] = $number;

            return $this->lookupFailure !== null ? throw $this->lookupFailure : $this->line;
        });
    }

    public function testAMobileIsLookedUpAndTextedFromTheCompanysNumber(): void
    {
        $this->messages->shouldReceive('create')
            ->once()
            ->with($this->to, ['from' => self::OUR_NUMBER, 'body' => 'A lead needs you'])
            ->andReturn((object) ['sid' => 'SM-accepted']);

        $delivery = $this->text();

        $this->assertSame(DeliveryStatusEnum::ACCEPTED, $delivery->status);
        $this->assertSame('SM-accepted', $delivery->external_id);
        $this->assertNull($delivery->request->people_id);
        $this->assertNull($delivery->message_id, 'a text to no person is filed in no conversation');
        $this->assertSame([$this->to], $this->lookedUp);
    }

    public function testTheTextNamesTheCompanysReceiverSoItsReceiptsComeBack(): void
    {
        $receiver = $this->receiver();
        $this->messages->shouldReceive('create')
            ->once()
            ->with(
                $this->to,
                ['from' => self::OUR_NUMBER, 'body' => 'A lead needs you', 'statusCallback' => $receiver->getUrl()]
            )
            ->andReturn((object) ['sid' => 'SM-with-callback']);

        $this->assertSame(DeliveryStatusEnum::ACCEPTED, $this->text()->status);
    }

    #[DataProvider('linesThatAreNotTexted')]
    public function testALineThatCannotTakeATextIsRefusedBeforeTwilioIsAsked(object $line, string $code): void
    {
        $this->line = $line;
        $this->messages->shouldNotReceive('create');

        $delivery = $this->text();

        $this->assertSame(DeliveryStatusEnum::FAILED, $delivery->status);
        $this->assertSame($code, $delivery->error_code);
        $this->assertSame([$this->to], $this->lookedUp);
    }

    public static function linesThatAreNotTexted(): array
    {
        return [
            'landline' => [self::line(['type' => 'landline']), 'not_mobile'],
            'unknown type' => [self::line([]), 'not_mobile'],
            'VoIP on an unknown carrier' => [
                self::line(['type' => 'nonFixedVoip', 'carrier_name' => 'Some VoIP Co']),
                'non_fixed_voip',
            ],
            'invalid' => [
                (object) ['valid' => false, 'lineTypeIntelligence' => [], 'lineStatus' => []],
                'invalid_number',
            ],
            'inactive' => [self::line(['type' => 'mobile'], 'inactive'), 'line_inactive'],
        ];
    }

    public function testAVoipNumberOnACarrierKnownToCarryTextsIsTexted(): void
    {
        $this->line = self::line(['type' => 'nonFixedVoip', 'carrier_name' => 'Bandwidth.com CLEC, LLC - IL']);
        $this->accepts(1);

        $this->assertSame(DeliveryStatusEnum::ACCEPTED, $this->text()->status);
    }

    public function testASecondTextToTheSameNumberIsNotLookedUpAgain(): void
    {
        $this->accepts(2);

        $this->text();
        // The same number as someone typed it: the verdict is kept by E.164.
        $this->text(substr($this->to, 2));

        $this->assertSame([$this->to], $this->lookedUp);
    }

    /**
     * A phone that was off at the first hand-off must not lose a month of them, in every company.
     */
    #[DataProvider('refusalsThatMayNotLast')]
    public function testARefusalThatMayNotLastIsAskedAgainOnTheNextText(object $line): void
    {
        $this->line = $line;
        $this->accepts(1);

        $this->assertSame(DeliveryStatusEnum::FAILED, $this->text()->status);

        $this->line = self::line(['type' => 'mobile']);

        $this->assertSame(DeliveryStatusEnum::ACCEPTED, $this->text()->status);
        $this->assertSame([$this->to, $this->to], $this->lookedUp);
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

    public function testALandlineIsRememberedAndRefusedWithTheSameReasonWithoutAnotherLookup(): void
    {
        $this->line = self::line(['type' => 'landline']);
        $this->messages->shouldNotReceive('create');

        $first = $this->text();
        $second = $this->text();

        $this->assertSame('not_mobile', $second->error_code);
        $this->assertSame($first->error, $second->error);
        $this->assertSame([$this->to], $this->lookedUp);
    }

    #[DataProvider('keptValuesThatAreNotAVerdict')]
    public function testAKeptValueThatIsNotAVerdictIsLookedUpAgain(mixed $kept): void
    {
        Cache::put('twilio:sms-line-verdict:' . $this->to, $kept, 60);
        $this->accepts(1);

        $this->assertSame(DeliveryStatusEnum::ACCEPTED, $this->text()->status);
        $this->assertSame([$this->to], $this->lookedUp);
    }

    public static function keptValuesThatAreNotAVerdict(): array
    {
        return [
            'another shape' => [['foo' => 'bar']],
            'a code that is not text' => [['code' => 1, 'reason' => 'x', 'line_type' => 'mobile']],
            'a refusal with no reason' => [['code' => 'not_mobile', 'reason' => null, 'line_type' => 'landline']],
            'no line type' => [['code' => null, 'reason' => null]],
            'not an array' => ['not_mobile'],
        ];
    }

    #[DataProvider('phonesAsTyped')]
    public function testANumberIsLookedUpAndRememberedByItsE164Form(string $typed, string $e164): void
    {
        $this->messages->shouldReceive('create')
            ->once()
            ->with($e164, Mockery::type('array'))
            ->andReturn((object) ['sid' => 'SM-typed']);

        $this->text($typed);

        $this->assertSame([$e164], $this->lookedUp);
        $this->assertSame(
            ['code' => null, 'reason' => null, 'line_type' => 'mobile'],
            Cache::get('twilio:sms-line-verdict:' . $e164)
        );
    }

    public static function phonesAsTyped(): array
    {
        return [
            '10 digits' => ['8295550142', self::TYPED_NUMBER],
            'spaces' => ['829 555 0142', self::TYPED_NUMBER],
            'dashes' => ['829-555-0142', self::TYPED_NUMBER],
            'parentheses' => ['(829) 555-0142', self::TYPED_NUMBER],
            'dots' => ['829.555.0142', self::TYPED_NUMBER],
            '11 digits' => ['18295550142', self::TYPED_NUMBER],
            'E.164 with spaces' => ['+1 829 555 0142', self::TYPED_NUMBER],
            'padded' => ['  +18295550142 ', self::TYPED_NUMBER],
            'non-US E.164' => ['+44 7700 900123', '+447700900123'],
        ];
    }

    #[DataProvider('phonesThatAreNotNumbers')]
    public function testSomethingThatIsNotANumberIsNeitherLookedUpNorTexted(string $typed): void
    {
        $this->messages->shouldNotReceive('create');

        $delivery = $this->text($typed);

        $this->assertSame(DeliveryStatusEnum::FAILED, $delivery->status);
        $this->assertSame('no_address', $delivery->error_code);
        $this->assertSame([], $this->lookedUp);
    }

    public static function phonesThatAreNotNumbers(): array
    {
        return [
            'letters' => ['call me'],
            'punctuation' => ['(---) --- ----'],
            'plus only' => ['+'],
        ];
    }

    public function testALookupThatFailsMeansNoTextAndIsNotRemembered(): void
    {
        $this->lookupFailure = new RestException('Service unavailable', 20500, 503);
        $this->accepts(1);

        $failed = $this->text();

        $this->assertSame(DeliveryStatusEnum::FAILED, $failed->status);
        $this->assertSame('lookup_failed', $failed->error_code);

        $this->lookupFailure = null;

        $this->assertSame(DeliveryStatusEnum::ACCEPTED, $this->text()->status);
        $this->assertSame([$this->to, $this->to], $this->lookedUp);
    }

    public function testTheSendingNumberIsNotTextedNorLookedUp(): void
    {
        $this->messages->shouldNotReceive('create');

        $delivery = $this->text('(809) 555-0100');

        $this->assertSame('same_number', $delivery->error_code);
        $this->assertSame([], $this->lookedUp);
    }

    #[DataProvider('carrierFailureCodes')]
    public function testACarrierFailureOnTheTextKeepsTheNumberOutForThatCompanyOnly(string $code): void
    {
        $this->accepts(1);
        $sent = $this->text();

        $result = $this->receipt(['MessageSid' => $sent->external_id, 'ErrorCode' => $code, 'To' => $this->to]);

        $this->assertSame('Twilio status recorded on delivery', $result['message']);

        $refused = $this->text();

        $this->assertSame(DeliveryStatusEnum::FAILED, $refused->status);
        $this->assertSame(LineMemoryService::BLOCKED_NUMBER, $refused->error_code);
        $this->assertSame([$this->to], $this->lookedUp, 'a blocked number is not looked up again');
        $this->assertFalse(
            LineMemoryService::isBlocked($this->otherCompany(), $this->to),
            'one company\'s failure says nothing about another company\'s route to the number'
        );
    }

    public static function carrierFailureCodes(): array
    {
        return [
            '30003' => ['30003'],
            '30005' => ['30005'],
            '30006' => ['30006'],
            '21610' => ['21610'],
            'padded' => [' 30006 '],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('receiptsThatBlockNothing')]
    public function testAReceiptThatNamesNoCarrierFailureBlocksNothing(array $payload): void
    {
        $this->accepts(2);
        $sent = $this->text();

        $this->receipt(['MessageSid' => $sent->external_id, 'To' => $this->to, ...$payload]);

        $this->assertSame(DeliveryStatusEnum::ACCEPTED, $this->text()->status);
    }

    public static function receiptsThatBlockNothing(): array
    {
        return [
            'a code that is not a carrier failure' => [['ErrorCode' => '30007']],
            'a code that only starts like one' => [['ErrorCode' => '300060']],
            'delivered' => [['MessageStatus' => 'delivered']],
            'empty error code' => [['ErrorCode' => '']],
        ];
    }

    public function testAReceiptForATextThatIsNotOnTheLedgerIsIgnoredAndBlocksNothing(): void
    {
        $result = $this->receipt(['MessageSid' => 'SM-unknown-' . uniqid(), 'ErrorCode' => '30006', 'To' => $this->to]);

        $this->assertSame(
            ['message' => 'No outbound text on record for this MessageSid, ignored', 'sid' => $result['sid']],
            $result
        );
        $this->assertFalse(LineMemoryService::isBlocked($this->currentCompany(), $this->to));
    }

    public function testACarrierFailureOnATextToAPersonMarksTheirContactAndRemembersNothing(): void
    {
        $person = $this->personWithCellphone($this->to);
        $delivery = $this->communication()->send($person, 'Hello', channels: ['sms'])->delivery(ChannelTypeEnum::SMS);
        $delivery->forceFill([
            'status' => DeliveryStatusEnum::ACCEPTED,
            'external_id' => 'SM-person-30006',
            'accepted_at' => now(),
        ])->saveOrFail();

        $this->receipt(['MessageSid' => 'SM-person-30006', 'ErrorCode' => '30006', 'To' => $this->to]);

        $this->assertSame(DeliveryStatusEnum::FAILED, $delivery->fresh()->status);
        $this->assertTrue($person->fresh()->isPhoneUndeliverable($this->to));
        $this->assertFalse(LineMemoryService::isBlocked($this->currentCompany(), $this->to));
    }

    /**
     * A colleague's number can also be a customer's. The receipt is about the colleague's text, so
     * the customer keeps a number their own texts still reach.
     */
    public function testACarrierFailureOnAColleaguesTextLeavesACustomerWithTheSameNumberAlone(): void
    {
        $customer = $this->personWithCellphone($this->to);
        $this->accepts(1);
        $sent = $this->text();

        $this->receipt(['MessageSid' => $sent->external_id, 'ErrorCode' => '30005', 'To' => $this->to]);

        $this->assertTrue(LineMemoryService::isBlocked($this->currentCompany(), $this->to));
        $this->assertFalse($customer->fresh()->isPhoneUndeliverable($this->to));
    }

    /**
     * A retry goes to the number saved at the first attempt, which may since be someone else's.
     */
    public function testAFailedTextToNoPersonIsNotRetried(): void
    {
        $this->messages->shouldReceive('create')
            ->once()
            ->andThrow(new RestException('Service unavailable', 20500, 400));
        $failed = $this->text();
        $this->assertSame(DeliveryStatusEnum::FAILED, $failed->status);

        $this->assertFalse(new RetryDeliveryAction($failed)->execute());
        $this->assertSame(DeliveryStatusEnum::FAILED, $failed->fresh()->status);
    }

    /**
     * A delivery queued again by any other path is still filed in no conversation.
     */
    public function testATextToNoPersonDispatchedAgainIsFiledInNoConversation(): void
    {
        $this->messages->shouldReceive('create')
            ->once()
            ->andThrow(new RestException('Service unavailable', 20500, 400));
        $failed = $this->text();

        $this->accepts(1);
        $failed->forceFill(['status' => DeliveryStatusEnum::PENDING, 'error_code' => null])->saveOrFail();
        new DispatchDeliveryAction($failed->fresh())->execute();

        $sent = $failed->fresh();
        $this->assertSame(DeliveryStatusEnum::ACCEPTED, $sent->status);
        $this->assertNull($sent->message_id);
    }

    public function testARecipientTwilioUnsubscribedIsKeptOutAfterTheRefusal(): void
    {
        $this->messages->shouldReceive('create')
            ->once()
            ->andThrow(new RestException('Attempt to send to unsubscribed recipient', 21610, 400));

        $refused = $this->text();

        $this->assertSame(DeliveryStatusEnum::FAILED, $refused->status);
        $this->assertSame('21610', $refused->error_code);
        $this->assertSame(LineMemoryService::BLOCKED_NUMBER, $this->text()->error_code);
    }

    public function testARefusalThatIsNotAnOptOutBlocksNothing(): void
    {
        $this->messages->shouldReceive('create')
            ->twice()
            ->andThrow(new RestException('The To number is not a valid phone number', 21211, 400));

        $this->text();

        $this->assertSame('21211', $this->text()->error_code);
    }

    /**
     * The tests above replace the Lookup; this one takes the real call, so the fields the rule
     * reads are the ones asked for.
     */
    public function testTheLookupAsksTwilioForTheFieldsTheRuleReads(): void
    {
        $number = Mockery::mock();
        $number->shouldReceive('fetch')
            ->once()
            ->with(['fields' => LineVerdict::LOOKUP_FIELDS])
            ->andReturn($this->line);
        $v2 = Mockery::mock();
        $v2->shouldReceive('phoneNumbers')->once()->with($this->to)->andReturn($number);
        $client = Mockery::mock(TwilioClient::class);
        $client->lookups = (object) ['v2' => $v2];
        $client->messages = $this->messages;
        $this->accepts(1);

        app()->instance(SmsTransport::class, new class ($client) extends SmsTransport {
            public function __construct(
                private readonly TwilioClient $twilio
            ) {
            }

            protected function client(Delivery $delivery): TwilioClient
            {
                return $this->twilio;
            }
        });

        $this->assertSame('line_type_intelligence,line_status', LineVerdict::LOOKUP_FIELDS);
        $this->assertSame(DeliveryStatusEnum::ACCEPTED, $this->text()->status);
    }

    private function accepts(int $times): void
    {
        $this->messages->shouldReceive('create')
            ->times($times)
            ->andReturnUsing(fn (): object => (object) ['sid' => 'SM-' . uniqid()]);
    }

    private function text(?string $to = null): Delivery
    {
        return $this->communication()
            ->sendToAddress($to ?? $this->to, 'A lead needs you', ChannelTypeEnum::SMS)
            ->delivery(ChannelTypeEnum::SMS);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function receipt(array $payload): array
    {
        return new RecordStatusCallbackAction($this->receiver(), ['MessageStatus' => 'undelivered', ...$payload])
            ->execute();
    }

    private function receiver(): ReceiverWebhook
    {
        return new CommunicationReceivers()->ensure($this->currentApp(), $this->currentCompany(), 'twilio');
    }
}
