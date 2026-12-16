<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Twilio\Concerns;

use Closure;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Connectors\Twilio\Handlers\TwilioHandlers;
use Kanvas\Connectors\Twilio\SmsTransport;
use Mockery;
use Mockery\MockInterface;
use Twilio\Rest\Client as TwilioClient;

/**
 * The real Twilio transport, as the communication domain resolves it, with only Twilio faked: the
 * Messages API is the given mock, and the Lookup is whatever the closure answers.
 */
trait FakesTwilioSmsTransport
{
    /**
     * @param Closure(string): object $lookup what the Lookup answers for a number
     */
    protected function fakeTwilioSmsTransport(MockInterface $messages, Closure $lookup): void
    {
        config(['communication.providers' => [TwilioHandlers::class]]);

        $client = Mockery::mock(TwilioClient::class);
        $client->messages = $messages;

        app()->instance(SmsTransport::class, new class ($client, $lookup) extends SmsTransport {
            public function __construct(
                private readonly TwilioClient $twilio,
                private readonly Closure $lookup
            ) {
            }

            protected function lineOf(Delivery $delivery, string $number): object
            {
                return ($this->lookup)($number);
            }

            protected function client(Delivery $delivery): TwilioClient
            {
                return $this->twilio;
            }
        });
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
