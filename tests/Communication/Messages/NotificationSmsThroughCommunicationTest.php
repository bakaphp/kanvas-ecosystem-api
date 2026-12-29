<?php

declare(strict_types=1);

namespace Tests\Communication\Messages;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Kanvas\Communication\Messages\DataTransferObject\TransportResult;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Enums\OperationKindEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Messages\Models\Request;
use Kanvas\Notifications\Channels\SmsChannel;
use Kanvas\Notifications\Channels\TwilioSmsChannel;
use Kanvas\Notifications\Enums\NotificationChannelEnum;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use RuntimeException;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\Communication\Fixtures\FakeTransport;
use Tests\TestCase;

/**
 * A notification's text leaves through the company's SMS connection, whatever vendor is behind it,
 * and is recorded on the delivery ledger. The channel names no vendor: the provider here is a fake.
 */
final class NotificationSmsThroughCommunicationTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'crm', 'social'];

    private const string COMPANY_NUMBER = '+18095550100';

    private const string COLLEAGUE = '+18295550142';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = $this->useFakeProvider();
    }

    public function testTheTextLeavesFromTheCompanysConnectionToANumberThatIsNoPersons(): void
    {
        $connection = $this->defaultSmsConnection(number: self::COMPANY_NUMBER);

        $this->notify('(829) 555-0142');

        $this->assertCount(1, $this->transport->sent);
        $this->assertSame(self::COLLEAGUE, $this->transport->sent[0]['to']);
        $this->assertSame('A lead needs you', $this->transport->sent[0]['text']);

        $delivery = Delivery::query()->whereKey($this->transport->sent[0]['delivery_id'])->sole();

        $this->assertSame(DeliveryStatusEnum::ACCEPTED, $delivery->status);
        $this->assertSame($connection->getId(), $delivery->connection_id);
        $this->assertNull($delivery->message_id, 'a notification text is filed in no conversation');
        $this->assertNull($delivery->request->people_id);
        $this->assertSame(OperationKindEnum::SEND, $delivery->request->kind);
        $this->assertSame(SmsChannel::TAG, $delivery->request->tag);
        $this->assertSame('system', $delivery->request->sender['type']);
    }

    public function testACompanyWithNoSmsConnectionTextsNobodyAndRecordsNothing(): void
    {
        $this->notify();

        $this->assertSame([], $this->transport->sent);
        $this->assertFalse($this->notificationRequests()->exists());
    }

    public function testATextTheProviderRefusesIsLoggedWithoutTheFullNumberAndNeverThrown(): void
    {
        $this->defaultSmsConnection(number: self::COMPANY_NUMBER);
        $this->transport->sendResult = TransportResult::failed('not_mobile', self::COLLEAGUE . ' is a landline.');

        $logger = Mockery::spy(LoggerInterface::class);
        Log::partialMock()->shouldReceive('channel')->with('single')->andReturn($logger);

        $this->notify('(829) 555-0142');

        $this->assertSame(
            DeliveryStatusEnum::FAILED,
            $this->notificationRequests()->sole()->deliveries()->sole()->status
        );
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

    public function testATextWhoseOutcomeWasLostIsReportedOnceAndNeverThrown(): void
    {
        Exceptions::fake();
        $this->defaultSmsConnection(number: self::COMPANY_NUMBER);
        $this->transport->sendException = new RuntimeException('connection reset');

        $this->notify();

        Exceptions::assertReported(RuntimeException::class);
        $this->assertSame(
            DeliveryStatusEnum::UNKNOWN,
            $this->notificationRequests()->sole()->deliveries()->sole()->status
        );
    }

    public function testAPhoneThatIsNotANumberIsNotHandedToTheProvider(): void
    {
        $this->defaultSmsConnection(number: self::COMPANY_NUMBER);

        $this->notify('call me');

        $this->assertSame([], $this->transport->sent);
        $this->assertSame('no_address', $this->notificationRequests()->sole()->deliveries()->sole()->error_code);
    }

    /**
     * @param array<string, mixed> $sms
     */
    #[DataProvider('notificationsWithNothingToText')]
    public function testANotificationWithNothingToTextRecordsNothing(array $sms): void
    {
        $this->defaultSmsConnection(number: self::COMPANY_NUMBER);

        $this->notify(sms: $sms);

        $this->assertSame([], $this->transport->sent);
        $this->assertFalse($this->notificationRequests()->exists());
    }

    public static function notificationsWithNothingToText(): array
    {
        return [
            'zero as content' => [['content' => '0']],
            'empty content' => [['content' => '']],
            'no content' => [['content' => null]],
            'no phone' => [['phone' => '']],
            'no app' => [['app' => null]],
            'no company' => [['company' => null]],
        ];
    }

    public function testAnEmptyToSmsRecordsNothing(): void
    {
        $this->defaultSmsConnection(number: self::COMPANY_NUMBER);

        new SmsChannel()->send(new AnonymousNotifiable(), self::notification([]));

        $this->assertSame([], $this->transport->sent);
    }

    public function testTheSmsSlugsResolveToTheChannelAndTheNameAQueuedNotificationCarriesStillDoes(): void
    {
        $this->assertSame(SmsChannel::class, NotificationChannelEnum::getNotificationChannelBySlug('sms'));
        $this->assertSame(SmsChannel::class, NotificationChannelEnum::getNotificationChannelBySlug('twilio'));
        $this->assertSame(
            NotificationChannelEnum::SMS->value,
            NotificationChannelEnum::getChannelIdByClassReference(SmsChannel::class)
        );
        $this->assertSame(
            NotificationChannelEnum::SMS->value,
            NotificationChannelEnum::getChannelIdByClassReference(TwilioSmsChannel::class)
        );
        $this->assertSame(
            TwilioSmsChannel::class,
            NotificationChannelEnum::getNotificationChannelBySlug(TwilioSmsChannel::class)
        );
        $this->assertInstanceOf(SmsChannel::class, app(ChannelManager::class)->driver(TwilioSmsChannel::class));
    }

    public function testTheChannelImportsNoConnector(): void
    {
        $source = file_get_contents(new ReflectionClass(SmsChannel::class)->getFileName());

        $this->assertStringNotContainsString('Kanvas\\Connectors\\', $source);
    }

    /**
     * @param array<string, mixed> $sms overrides of what `toSms()` answers
     */
    private function notify(?string $to = null, array $sms = []): void
    {
        new SmsChannel()->send(new AnonymousNotifiable(), self::notification([
            'user_id' => null,
            'phone' => $to ?? self::COLLEAGUE,
            'content' => 'A lead needs you',
            'app' => $this->currentApp(),
            'company' => $this->currentCompany(),
            ...$sms,
        ]));
    }

    /**
     * @param array<string, mixed> $sms what `toSms()` answers
     */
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

    private function notificationRequests(): Builder
    {
        return Request::query()
            ->fromApp($this->currentApp())
            ->fromCompany($this->currentCompany()->getId())
            ->where('tag', SmsChannel::TAG);
    }
}
