<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Telnyx;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Telnyx\Enums\ConfigurationEnum;
use Kanvas\Connectors\Telnyx\Handlers\TelnyxHandler;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Regions\Models\Regions;
use Tests\TestCase;

final class TelnyxHandlerTest extends TestCase
{
    private Companies $company;
    private string $publicKey;

    /** @var list<string> the numbers on the Telnyx account */
    private array $numbers = ['+18095550700'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Companies::factory()->create();
        $this->publicKey = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));

        Http::fake(function (Request $request) {
            if (! $request->hasHeader('Authorization', 'Bearer KEY-good')) {
                return Http::response(['errors' => [['code' => '10009', 'title' => 'Authentication failed']]], 401);
            }

            if (str_ends_with($request->url(), '/balance')) {
                return Http::response(['data' => ['balance' => '10.00']]);
            }

            $asked = $request->data()['filter[phone_number]'] ?? null;
            $found = in_array($asked, $this->numbers, true) ? [['id' => '1', 'phone_number' => $asked]] : [];

            return Http::response(['data' => $found]);
        });
    }

    protected function tearDown(): void
    {
        foreach (ConfigurationEnum::cases() as $key) {
            $this->company->del($key->value);
        }

        parent::tearDown();
    }

    public function testConnectingStoresTheAccountOnTheCompany(): void
    {
        $this->assertTrue($this->handler(['from_number' => '+1 (809) 555-0700'])->setup());

        $this->assertSame('KEY-good', $this->company->get(ConfigurationEnum::API_KEY->value));
        $this->assertSame($this->publicKey, $this->company->get(ConfigurationEnum::PUBLIC_KEY->value));
        $this->assertSame('+18095550700', $this->company->get(ConfigurationEnum::FROM_PHONE_NUMBER->value));
    }

    public function testDisconnectingRemovesTheAccount(): void
    {
        $handler = $this->handler(['from_number' => '+18095550700']);
        $handler->setup();

        $handler->teardown();

        foreach (ConfigurationEnum::cases() as $key) {
            $this->assertEmpty($this->company->get($key->value), $key->value);
        }
    }

    public function testAKeyTelnyxRejectsSavesNothing(): void
    {
        $this->assertRefused($this->handler(['api_key' => 'KEY-bad']), 'Telnyx rejected the API key.');
    }

    public function testAPublicKeyThatIsNotEd25519SavesNothing(): void
    {
        $this->assertRefused(
            $this->handler(['public_key' => base64_encode('too short')]),
            'The Telnyx public key is not a base64 Ed25519 key.'
        );
    }

    public function testANumberNotOnTheAccountSavesNothing(): void
    {
        $this->assertRefused(
            $this->handler(['from_number' => '+18095550799']),
            'The number +18095550799 is not on this Telnyx account.'
        );
    }

    /**
     * A number from the previous account would make every text fail at Telnyx.
     */
    public function testANewAccountWithoutANumberDropsTheOldNumber(): void
    {
        $this->company->set(ConfigurationEnum::API_KEY->value, 'KEY-old');
        $this->company->set(ConfigurationEnum::FROM_PHONE_NUMBER->value, '+18095550700');

        $this->handler()->setup();

        $this->assertEmpty($this->company->get(ConfigurationEnum::FROM_PHONE_NUMBER->value));
    }

    private function handler(array $data = []): TelnyxHandler
    {
        return new TelnyxHandler(
            app(Apps::class),
            $this->company,
            new Regions(),
            $data + ['api_key' => 'KEY-good', 'public_key' => $this->publicKey]
        );
    }

    private function assertRefused(TelnyxHandler $handler, string $message): void
    {
        try {
            $handler->setup();
            $this->fail('The integration was accepted.');
        } catch (ValidationException $refused) {
            $this->assertSame($message, $refused->getMessage());
        }

        $this->assertEmpty($this->company->get(ConfigurationEnum::API_KEY->value));
    }
}
