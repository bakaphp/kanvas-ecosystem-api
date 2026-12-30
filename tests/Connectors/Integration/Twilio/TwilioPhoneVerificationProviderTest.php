<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Twilio;

use Baka\Contracts\AppInterface;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Twilio\Enums\ConfigurationEnum;
use Kanvas\Connectors\Twilio\Services\TwilioPhoneVerificationProvider;
use Kanvas\Exceptions\ValidationException;
use Override;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Twilio\AuthStrategy\AuthStrategy;
use Twilio\Http\Client as HttpClient;
use Twilio\Http\Response;
use Twilio\Rest\Client as TwilioClient;

#[Group('serial')]
final class TwilioPhoneVerificationProviderTest extends TestCase
{
    private const string BASE = 'https://verify.twilio.com/v2/Services/VAtest';

    private Apps $currentApp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->currentApp = app(Apps::class);
        $this->currentApp->set(ConfigurationEnum::TWILIO_VERIFICATION_SID->value, 'VAtest');
    }

    protected function tearDown(): void
    {
        $this->currentApp->del(ConfigurationEnum::TWILIO_VERIFICATION_SID->value);

        parent::tearDown();
    }

    public function testItTextsTheNumberAndReturnsTheVerification(): void
    {
        $http = $this->http(201, ['sid' => 'VE1', 'status' => 'pending']);

        $this->assertSame('VE1', $this->provider($http)->send($this->currentApp, '+13055550100'));
        $this->assertSame('POST ' . self::BASE . '/Verifications', $http->request);
        $this->assertSame('+13055550100', $http->data['To']);
        $this->assertSame('sms', $http->data['Channel']);
    }

    public function testItChecksTheCodeAgainstThatVerification(): void
    {
        $http = $this->http(201, ['sid' => 'VE1', 'valid' => true]);

        $this->assertTrue($this->provider($http)->check($this->currentApp, 'VE1', '123456'));
        $this->assertSame('POST ' . self::BASE . '/VerificationCheck', $http->request);
        $this->assertSame('VE1', $http->data['VerificationSid']);
        $this->assertSame('123456', $http->data['Code']);
        $this->assertFalse(
            $this->provider($this->http(201, ['valid' => false]))->check($this->currentApp, 'VE1', '000000')
        );
    }

    public function testItCancelsAVerification(): void
    {
        $http = $this->http(200, ['sid' => 'VE1', 'status' => 'canceled']);

        $this->provider($http)->cancel($this->currentApp, 'VE1');

        $this->assertSame('POST ' . self::BASE . '/Verifications/VE1', $http->request);
        $this->assertSame('canceled', $http->data['Status']);
    }

    public function testAVerificationTwilioNoLongerHasIsAWrongCode(): void
    {
        $provider = $this->provider($this->http(404, ['code' => 20404, 'message' => 'Not found']));

        $provider->cancel($this->currentApp, 'VE1');
        $this->assertFalse($provider->check($this->currentApp, 'VE1', '123456'));
    }

    public function testAFailureDoesNotQuoteThePhone(): void
    {
        $provider = $this->provider($this->http(400, ['code' => 60200, 'message' => 'Invalid To: +13055550100']));

        try {
            $provider->send($this->currentApp, '+13055550100');
            $this->fail('The failure was swallowed.');
        } catch (ValidationException $e) {
            $this->assertSame('Twilio Verify failed with error 60200', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }

    private function provider(HttpClient $http): TwilioPhoneVerificationProvider
    {
        return new class ($http) extends TwilioPhoneVerificationProvider {
            public function __construct(private HttpClient $http)
            {
            }

            #[Override]
            protected function client(AppInterface $app): TwilioClient
            {
                return new TwilioClient('ACtest', 'token', httpClient: $this->http);
            }
        };
    }

    private function http(int $status, array $body): HttpClient
    {
        return new class ($status, $body) implements HttpClient {
            public string $request = '';
            public array $data = [];

            public function __construct(private int $status, private array $body)
            {
            }

            #[Override]
            public function request(
                string $method,
                string $url,
                array $params = [],
                array $data = [],
                array $headers = [],
                ?string $user = null,
                ?string $password = null,
                ?int $timeout = null,
                ?AuthStrategy $authStrategy = null
            ): Response {
                $this->request = $method . ' ' . $url;
                $this->data = $data;

                return new Response($this->status, json_encode($this->body));
            }
        };
    }
}
