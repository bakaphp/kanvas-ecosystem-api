<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Twilio\Concerns;

use Closure;
use Illuminate\Notifications\Notification;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Twilio\Services\NotificationSmsGuardService;
use Kanvas\Notifications\Channels\TwilioSmsChannel;
use Mockery;
use Mockery\MockInterface;
use Twilio\Rest\Client as TwilioClient;

/**
 * The real notification channel and guard with only Twilio faked: the Messages API is the given
 * mock, and the Lookup is whatever the closure answers.
 */
trait FakesNotificationSms
{
    /**
     * @param Closure(string): object $lookup what the Lookup answers for an E.164 number
     */
    protected function fakeSmsGuard(Closure $lookup): NotificationSmsGuardService
    {
        return new class (Mockery::mock(TwilioClient::class), $lookup) extends NotificationSmsGuardService {
            public function __construct(
                TwilioClient $client,
                private readonly Closure $lookup
            ) {
                parent::__construct($client);
            }

            protected function lineOf(string $number): object
            {
                return ($this->lookup)($number);
            }
        };
    }

    protected function fakeSmsChannel(MockInterface $messages, NotificationSmsGuardService $guard): TwilioSmsChannel
    {
        $client = Mockery::mock(TwilioClient::class);
        $client->messages = $messages;

        return new class ($client, $guard) extends TwilioSmsChannel {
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

    /**
     * @param array<string, mixed> $sms what `toSms()` answers
     */
    protected static function smsNotification(array $sms): Notification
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

    /**
     * @param array<string, mixed> $intelligence the `line_type_intelligence` of a valid number
     */
    protected static function line(array $intelligence, string $status = 'active'): object
    {
        return (object) [
            'valid' => true,
            'lineTypeIntelligence' => $intelligence,
            'lineStatus' => ['status' => $status],
        ];
    }
}
