<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Twilio;

use Baka\Support\Str;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Kanvas\Communication\Connections\Services\CommunicationReceivers;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Twilio\Actions\RecordStatusCallbackAction;
use Kanvas\Connectors\Twilio\Enums\ConfigurationEnum;
use Kanvas\Connectors\Twilio\Handlers\TwilioHandlers;
use Kanvas\Connectors\Twilio\LineVerdict;
use Kanvas\Connectors\Twilio\Services\NotificationSmsGuardService;
use Kanvas\Notifications\Channels\TwilioSmsChannel;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\TestCase;
use Twilio\Exceptions\RestException;
use Twilio\Rest\Client as TwilioClient;

/**
 * Edge cases of the notification text guards: what the Lookup rule answers for odd Lookup payloads,
 * how a phone as a user typed it is read, and what a receipt for an unknown SID does.
 */
final class TwilioSmsChannelEdgeCasesTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'crm', 'social'];

    private const string OUR_NUMBER = '+18095550100';

    private const string TO = '+18295550142';

    private MockInterface $messages;

    private object $line;

    /** @var array<int, string> */
    private array $lookedUp = [];

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['communication.providers' => [TwilioHandlers::class]]);

        $this->messages = Mockery::mock();
        $this->line = self::line(['type' => 'mobile']);
        $this->currentCompany()->set(ConfigurationEnum::TWILIO_FROM_PHONE_NUMBER->value, self::OUR_NUMBER);
    }

    protected function tearDown(): void
    {
        $this->currentCompany()->del(ConfigurationEnum::TWILIO_FROM_PHONE_NUMBER->value);

        parent::tearDown();
    }

    /**
     * The rule as `SmsTransport::refusalForLine()` wrote it on 1.x before it was extracted, kept
     * here as the reference the extracted rule is compared against.
     *
     * @return array{0: ?string, 1: ?string, 2: string} [code, reason, lowercased line type]
     */
    private static function ruleBeforeExtraction(object $line, string $to): array
    {
        if (! $line->valid) {
            return ['invalid_number', $to . ' is not a valid phone number.', ''];
        }

        $received = trim((string) ($line->lineTypeIntelligence['type'] ?? ''));
        $lineType = strtolower($received);
        $isVoip = in_array($lineType, ['fixedvoip', 'nonfixedvoip'], true);

        if ($lineType !== 'mobile' && ! $isVoip) {
            $lookupError = $line->lineTypeIntelligence['error_code'] ?? null;

            return ['not_mobile', sprintf(
                '%s has line type %s; texts only go to mobile and VoIP numbers.',
                $to,
                match (true) {
                    $lineType !== '' => $received,
                    $lookupError !== null => sprintf('unknown (Twilio lookup error %s)', $lookupError),
                    default => 'unknown (Twilio returned no line type)',
                }
            ), $lineType];
        }

        $carrier = strtolower((string) ($line->lineTypeIntelligence['carrier_name'] ?? ''));
        $keywords = ['svr', 'bandwidth', 'onvoy', 'sinch', 'twilio', 'telnyx', 'peerless', 'level 3', 'enflick'];

        if ($isVoip && ! Str::contains($carrier, $keywords)) {
            return $lineType === 'nonfixedvoip'
                ? ['non_fixed_voip', 'Non Fixed Voip', $lineType]
                : ['voip_without_sms', 'VOIP without SMS', $lineType];
        }

        $lineStatus = strtolower((string) ($line->lineStatus['status'] ?? 'unknown'));

        return in_array($lineStatus, ['inactive', 'unreachable'], true)
            ? ['line_' . $lineStatus, $to . ' is ' . $lineStatus . ' and cannot receive texts.', $lineType]
            : [null, null, $lineType];
    }

    public function testTheExtractedRuleAnswersEveryLookupAsTheTransportDidBeforeIt(): void
    {
        $types = [
            'absent', null, '', ' ', 'mobile', 'MOBILE', ' Mobile ', 'landline', 'LANDLINE', 'Landline ',
            'fixedVoip', 'FIXEDVOIP', 'nonFixedVoip', 'NONFIXEDVOIP', 'tollFree', 'unknown', 'pager', 'voip',
        ];
        $carriers = [
            'absent', null, '', 'Some VoIP Co', 'Bandwidth.com CLEC, LLC - IL', 'BANDWIDTH', 'Level 3 Comm',
            'T-Mobile USA SVR', 'Enflick',
        ];
        $statuses = ['absent', null, [], ['status' => null], 'active', 'INACTIVE', 'inactive', 'Unreachable', 'reachable', 'unknown'];
        $errors = ['absent', null, 60600, '60601'];
        $compared = 0;

        foreach ([true, false] as $valid) {
            foreach ($types as $type) {
                foreach ($carriers as $carrier) {
                    foreach ($statuses as $status) {
                        foreach ($errors as $error) {
                            $intelligence = [];
                            $type === 'absent' || $intelligence['type'] = $type;
                            $carrier === 'absent' || $intelligence['carrier_name'] = $carrier;
                            $error === 'absent' || $intelligence['error_code'] = $error;

                            $line = (object) ['valid' => $valid, 'lineTypeIntelligence' => $intelligence];

                            if ($status !== 'absent') {
                                $line->lineStatus = is_string($status) ? ['status' => $status] : $status;
                            } else {
                                $line->lineStatus = null;
                            }

                            $verdict = LineVerdict::fromLookup($line, self::TO);

                            $this->assertSame(
                                self::ruleBeforeExtraction($line, self::TO),
                                [$verdict->code, $verdict->reason, $verdict->lineType],
                                json_encode($line)
                            );
                            $this->assertSame($verdict->code !== null, $verdict->isRefused());
                            $this->assertSame($verdict->lineType === 'landline', $verdict->isLandline());
                            $compared++;
                        }
                    }
                }
            }
        }

        // No `line_type_intelligence` at all: what Twilio answers when the package is not on the account.
        $bare = (object) ['valid' => true, 'lineTypeIntelligence' => null, 'lineStatus' => null];
        $verdict = LineVerdict::fromLookup($bare, self::TO);
        $this->assertSame(self::ruleBeforeExtraction($bare, self::TO), [$verdict->code, $verdict->reason, $verdict->lineType]);
        $this->assertSame('not_mobile', $verdict->code);

        $this->assertGreaterThan(10000, $compared);
    }

    public function testTheMarkOfAnAlreadyKnownNonFixedVoipReadsAsOn1x(): void
    {
        $marked = LineVerdict::nonFixedVoip();

        $this->assertSame('non_fixed_voip', $marked->code);
        $this->assertSame('Non Fixed Voip', $marked->reason);
        $this->assertTrue($marked->isRefused());
    }

    #[DataProvider('phonesAsTyped')]
    public function testAPhoneIsLookedUpAndRememberedByItsE164Form(string $typed, string $e164): void
    {
        $this->messages->shouldReceive('create')->once()->with($typed, Mockery::type('array'));

        $this->notify($typed);

        $this->assertSame([$e164], $this->lookedUp);
        $this->assertSame(['code' => null], Cache::get('twilio:sms-line-verdict:' . $e164));
    }

    public static function phonesAsTyped(): array
    {
        return [
            '10 digits' => ['8295550142', '+18295550142'],
            'spaces' => ['829 555 0142', '+18295550142'],
            'dashes' => ['829-555-0142', '+18295550142'],
            'parentheses' => ['(829) 555-0142', '+18295550142'],
            'dots' => ['829.555.0142', '+18295550142'],
            '11 digits' => ['18295550142', '+18295550142'],
            'E.164' => ['+18295550142', '+18295550142'],
            'E.164 with spaces' => ['+1 829 555 0142', '+18295550142'],
            'padded' => ['  +18295550142 ', '+18295550142'],
            'non-US E.164' => ['+44 7700 900123', '+447700900123'],
            'non-US 13 digits' => ['+34 612 345 678', '+34612345678'],
        ];
    }

    #[DataProvider('phonesThatAreNotNumbers')]
    public function testSomethingThatIsNotANumberIsNeitherLookedUpNorTexted(string $typed): void
    {
        $this->messages->shouldNotReceive('create');

        $this->notify($typed);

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

    /**
     * The sending number as the company saved it and the recipient as the user typed it are the same
     * number however each is spelled.
     */
    #[DataProvider('spellingsOfTheSendingNumber')]
    public function testTheSendingNumberIsRecognisedHoweverEachSideSpellsIt(string $from, string $to): void
    {
        $this->currentCompany()->set(ConfigurationEnum::TWILIO_FROM_PHONE_NUMBER->value, $from);
        $this->messages->shouldNotReceive('create');

        $this->notify($to);

        $this->assertSame([], $this->lookedUp);
    }

    public static function spellingsOfTheSendingNumber(): array
    {
        return [
            'from national, to E.164' => ['(809) 555-0100', '+18095550100'],
            'from E.164, to 10 digits' => ['+18095550100', '8095550100'],
            'from 11 digits, to dashed' => ['18095550100', '1-809-555-0100'],
            'from spaced, to dotted' => ['+1 809 555 0100', '809.555.0100'],
        ];
    }

    public function testANumberThatPassedIsRefusedOnceItIsBlockedAndIsNotLookedUpAgain(): void
    {
        $this->messages->shouldReceive('create')->once();
        $this->notify();

        $this->assertTrue(NotificationSmsGuardService::blockOnCarrierFailure($this->currentCompany(), '(829) 555-0142', '30003'));

        $this->notify();
        $this->notify('829-555-0142');

        $this->assertSame([self::TO], $this->lookedUp);
        $this->assertSame(
            NotificationSmsGuardService::BLOCKED_NUMBER,
            $this->guard()->refusalFor($this->currentCompany(), self::OUR_NUMBER, self::TO)
        );
    }

    public function testACachedValueThatIsNotAVerdictIsLookedUpAgain(): void
    {
        Cache::put('twilio:sms-line-verdict:' . self::TO, 'mobile', 60);
        $this->messages->shouldReceive('create')->once();

        $this->notify();

        $this->assertSame([self::TO], $this->lookedUp);
    }

    public function testNoStatusCallbackIsSentWhenTheNotificationCarriesNoApp(): void
    {
        $this->receiver();
        $this->messages->shouldReceive('create')
            ->once()
            ->with(self::TO, ['from' => self::OUR_NUMBER, 'body' => 'A lead needs you']);

        $this->notify(sms: ['app' => null]);
    }

    public function testNoStatusCallbackIsSentWhileTheCompanysReceiverIsInactive(): void
    {
        $receiver = $this->receiver();
        $receiver->is_active = false;
        $receiver->saveOrFail();

        $this->messages->shouldReceive('create')
            ->once()
            ->with(self::TO, ['from' => self::OUR_NUMBER, 'body' => 'A lead needs you']);

        $this->notify();
    }

    #[DataProvider('contentThatIsNotAText')]
    public function testFalsyContentIsNeitherLookedUpNorTexted(mixed $content): void
    {
        $this->messages->shouldNotReceive('create');

        $this->notify(sms: ['content' => $content]);

        $this->assertSame([], $this->lookedUp);
    }

    public static function contentThatIsNotAText(): array
    {
        return ['zero' => ['0'], 'empty' => [''], 'null' => [null]];
    }

    public function testAnEmptyToSmsIsNeitherLookedUpNorTexted(): void
    {
        $this->messages->shouldNotReceive('create');

        $this->channel()->send(new AnonymousNotifiable(), self::notification([]));

        $this->assertSame([], $this->lookedUp);
    }

    public function testAnUnsubscribedRefusalThatIsNotABadRequestBlocksTheNumberAndStillThrows(): void
    {
        $this->messages->shouldReceive('create')
            ->once()
            ->andThrow(new RestException('Attempt to send to unsubscribed recipient', 21610, 403));

        try {
            $this->notify();
            $this->fail('a refusal that is not a 400 is thrown, as on 1.x');
        } catch (RestException $exception) {
            $this->assertSame(21610, $exception->getCode());
        }

        $this->assertSame(
            NotificationSmsGuardService::BLOCKED_NUMBER,
            $this->guard()->refusalFor($this->currentCompany(), self::OUR_NUMBER, self::TO)
        );
    }

    public function testABadRequestThatIsNotAnOptOutBlocksNothing(): void
    {
        $this->messages->shouldReceive('create')
            ->twice()
            ->andThrow(new RestException('The To number is not a valid phone number', 21211, 400));

        $this->notify();
        $this->notify();

        $this->assertNull($this->guard()->refusalFor($this->currentCompany(), self::OUR_NUMBER, self::TO));
    }

    public function testASkippedTextIsLoggedWithoutTheFullNumber(): void
    {
        $this->line = self::line(['type' => 'landline']);
        $this->messages->shouldNotReceive('create');

        $logger = Mockery::spy(LoggerInterface::class);
        Log::partialMock()->shouldReceive('channel')->with('single')->andReturn($logger);

        $this->notify('(829) 555-0142');

        $logger->shouldHaveReceived('warning')
            ->once()
            ->withArgs(function (string $message, array $context): bool {
                $logged = $message . json_encode($context);

                return $context['reason'] === 'not_mobile'
                    && $context['phone_last4'] === '0142'
                    && ! str_contains(Str::digitsOnly($logged), '8295550142')
                    && ! str_contains($logged, '555-0142');
            });
    }

    #[DataProvider('carrierFailureCodes')]
    public function testAReceiptForAnUnknownSidWithACarrierFailureBlocksTheNumber(string $code): void
    {
        $result = $this->receipt(['ErrorCode' => $code, 'To' => self::TO]);

        $this->assertSame('No outbound text on record for this MessageSid, ignored', $result['message']);
        $this->assertTrue($result['destination_blocked']);
        $this->assertSame(
            NotificationSmsGuardService::BLOCKED_NUMBER,
            $this->guard()->refusalFor($this->currentCompany(), self::OUR_NUMBER, '829 555 0142')
        );
        $this->assertSame([], $this->lookedUp);
    }

    public static function carrierFailureCodes(): array
    {
        return ['30003' => ['30003'], '30005' => ['30005'], '30006' => ['30006'], '21610' => ['21610'], 'padded' => [' 30006 ']];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('receiptsThatBlockNothing')]
    public function testAReceiptForAnUnknownSidThatNamesNoCarrierFailureOrNoNumberBlocksNothing(array $payload): void
    {
        $result = $this->receipt($payload);

        $this->assertSame('No outbound text on record for this MessageSid, ignored', $result['message']);
        $this->assertFalse($result['destination_blocked']);
        $this->assertNull($this->guard()->refusalFor($this->currentCompany(), self::OUR_NUMBER, self::TO));
    }

    public static function receiptsThatBlockNothing(): array
    {
        return [
            'a code that is not a carrier failure' => [['ErrorCode' => '30007', 'To' => self::TO]],
            'a code that only starts like one' => [['ErrorCode' => '300060', 'To' => self::TO]],
            'no error code' => [['To' => self::TO, 'MessageStatus' => 'delivered']],
            'empty error code' => [['ErrorCode' => '', 'To' => self::TO]],
            'no To' => [['ErrorCode' => '30006']],
            'empty To' => [['ErrorCode' => '30006', 'To' => '']],
            'a To that is not a number' => [['ErrorCode' => '30006', 'To' => 'whatsapp:']],
        ];
    }

    public function testAReceiptWithoutSidOrStatusIsRefusedAsOn1xAndBlocksNothing(): void
    {
        $result = new RecordStatusCallbackAction($this->receiver(), ['ErrorCode' => '30006', 'To' => self::TO])->execute();

        $this->assertSame(['status' => 422, 'message' => 'MessageSid and MessageStatus are required'], $result);
        $this->assertNull($this->guard()->refusalFor($this->currentCompany(), self::OUR_NUMBER, self::TO));
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function receipt(array $payload): array
    {
        return new RecordStatusCallbackAction($this->receiver(), [
            'MessageSid' => 'SM-notification-' . uniqid(),
            'MessageStatus' => 'undelivered',
            ...$payload,
        ])->execute();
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

    /**
     * @param array<string, mixed> $sms overrides of what `toSms()` answers
     */
    private function notify(?string $to = null, array $sms = []): void
    {
        $this->channel()->send(new AnonymousNotifiable(), self::notification([
            'user_id' => null,
            'phone' => $to ?? self::TO,
            'content' => 'A lead needs you',
            'app' => $this->currentApp(),
            'company' => $this->currentCompany(),
            ...$sms,
        ]));
    }

    private static function notification(array $sms): Notification
    {
        return new class ($sms) extends Notification {
            public function __construct(
                private readonly array $sms
            ) {
            }

            public function toSms(object $notifiable): array
            {
                return $this->sms;
            }
        };
    }

    private function channel(): TwilioSmsChannel
    {
        $client = Mockery::mock(TwilioClient::class);
        $client->messages = $this->messages;

        return new class ($client, $this->guard()) extends TwilioSmsChannel {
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
    }

    private function guard(): NotificationSmsGuardService
    {
        return new class (Mockery::mock(TwilioClient::class), $this) extends NotificationSmsGuardService {
            public function __construct(
                TwilioClient $client,
                private readonly TwilioSmsChannelEdgeCasesTest $test
            ) {
                parent::__construct($client);
            }

            protected function lineOf(string $number): object
            {
                return $this->test->lookedUp($number);
            }
        };
    }

    public function lookedUp(string $number): object
    {
        $this->lookedUp[] = $number;

        return $this->line;
    }
}
