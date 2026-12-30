<?php

declare(strict_types=1);

namespace Tests\Connectors\Domex;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Domex\Client;
use Kanvas\Connectors\Domex\Enums\ConfigurationEnum;
use Kanvas\Connectors\Domex\Handlers\DomexHandler;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Orders\Enums\DeliveryOrderStatusEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Connectors\Traits\HasDomexConfiguration;
use Tests\GraphQL\Inventory\Traits\InventoryCases;
use Tests\TestCase;

final class DomexHandlerTest extends TestCase
{
    use DatabaseTransactions;
    use HasDomexConfiguration;
    use InventoryCases;

    protected $connectionsToTransact = [null, 'workflow', 'commerce', 'inventory', 'ecosystem'];

    private Companies $company;
    private Regions $region;
    private string $secret;
    private string $password;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->company = Companies::factory()->create();
        $this->region = $this->createDefaultRegion($this->company, app(Apps::class), auth()->user());
        $this->secret = 'secret-' . uniqid();
        $this->password = 'password-' . uniqid();
    }

    public function testSetupStoresTheCredentialsEncryptedAndValidatesWithAToken(): void
    {
        Http::fake([self::DOMEX_TOKEN_URL => Http::response(['access_token' => 'tok-1', 'expires_in' => 3600])]);

        $this->assertTrue($this->handler($this->setupData())->setup());

        $this->assertSame('client-1', $this->company->get(ConfigurationEnum::CLIENT_ID->value));
        $this->assertSame($this->secret, $this->company->get(ConfigurationEnum::CLIENT_SECRET->value));
        $this->assertTrue($this->company->isSecret(ConfigurationEnum::CLIENT_SECRET->value));
        $this->assertSame('cabinet-user', $this->company->get(ConfigurationEnum::USERNAME->value));
        $this->assertSame($this->password, $this->company->get(ConfigurationEnum::PASSWORD->value));
        $this->assertTrue($this->company->isSecret(ConfigurationEnum::PASSWORD->value));
        $this->assertNull($this->company->get(ConfigurationEnum::SCOPE->value));
        $this->assertSame(self::DOMEX_API_HOST, $this->company->get(ConfigurationEnum::BASE_URL->value));
        $this->assertNotNull(DeliveryOrderStatusEnum::VERIFYING->forApp(app(Apps::class)), 'Connecting Domex creates the delivery order type');
        Http::assertSent(fn (Request $request): bool => $request->url() === self::DOMEX_TOKEN_URL
            && $request['grant_type'] === 'password'
            && $request['client_id'] === 'client-1'
            && $request['username'] === 'cabinet-user'
            && $request['password'] === $this->password
            && ! isset($request['scope']));
    }

    public function testSetupReportsFailureWhenDomexRejectsTheCredentials(): void
    {
        Http::fake([self::DOMEX_TOKEN_URL => Http::response(['error' => 'invalid_client'], 401)]);

        $this->assertFalse($this->handler($this->setupData())->setup());
    }

    #[DataProvider('missingFields')]
    public function testSetupNamesTheMissingField(string $field): void
    {
        $data = $this->setupData();
        $data[$field] = ' ';

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage($field);

        $this->handler($data)->setup();
    }

    public static function missingFields(): array
    {
        return [
            'client id' => ['client_id'],
            'client secret' => ['client_secret'],
            'username' => ['username'],
            'password' => ['password'],
        ];
    }

    #[DataProvider('foreignUrls')]
    public function testSetupRefusesAUrlOutsideIplus(string $field, string $url): void
    {
        $data = $this->setupData();
        $data[$field] = $url;

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Domex URLs must be https on iplus.tech');

        $this->handler($data)->setup();
    }

    public static function foreignUrls(): array
    {
        return [
            'metadata host' => ['base_url', 'https://169.254.169.254/latest'],
            'look-alike host' => ['token_url', 'https://login.iplus.tech.evil.com/oauth2/token'],
            'plain http' => ['base_url', 'http://api.iplus.tech/v2'],
        ];
    }

    public function testTeardownRemovesEveryStoredSetting(): void
    {
        Http::fake([self::DOMEX_TOKEN_URL => Http::response(['access_token' => 'tok-1', 'expires_in' => 3600])]);
        $handler = $this->handler($this->setupData() + ['scope' => 'iplus.read']);
        $handler->setup();

        $handler->teardown();

        foreach (ConfigurationEnum::cases() as $key) {
            $this->assertNull($this->company->get($key->value), $key->value);
        }
    }

    public function testTheTokenIsReusedUntilItExpiresAndNotSharedWithOtherCredentials(): void
    {
        Http::fake([
            self::DOMEX_TOKEN_URL => Http::sequence()
                ->push(['access_token' => 'tok-1', 'expires_in' => 3600])
                ->push(['access_token' => 'tok-2', 'expires_in' => 3600]),
            self::DOMEX_API_HOST . '/*' => Http::response(['ok' => true]),
        ]);
        $this->configureDomex($this->company, 'client-1');
        $other = Companies::factory()->create();
        $this->configureDomex($other, 'client-2');

        new Client($this->company)->get('/Courier/Trackings', ['Tracking' => 'G1']);
        new Client($this->company)->get('/Courier/Trackings', ['Tracking' => 'G2']);
        new Client($other)->get('/Courier/Trackings', ['Tracking' => 'G3']);

        $tokens = Http::recorded()
            ->map(fn (array $pair): string => $pair[0]->header('Authorization')[0] ?? '')
            ->filter(fn (string $header): bool => $header !== '')
            ->values()
            ->all();
        $this->assertSame(['Bearer tok-1', 'Bearer tok-1', 'Bearer tok-2'], $tokens);
    }

    public function testATokenWithoutLifetimeIsNotCached(): void
    {
        Http::fake([
            self::DOMEX_TOKEN_URL => Http::sequence()
                ->push(['access_token' => 'tok-1'])
                ->push(['access_token' => 'tok-2']),
        ]);
        $this->configureDomex($this->company, 'client-3');

        $this->assertSame('tok-1', new Client($this->company)->accessToken());
        $this->assertSame('tok-2', new Client($this->company)->accessToken());
    }

    public function testClientFailsClearlyWithoutCredentials(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(ConfigurationEnum::CLIENT_ID->value);

        new Client(Companies::factory()->create())->accessToken();
    }

    private function handler(array $data): DomexHandler
    {
        return new DomexHandler(
            app: app(Apps::class),
            company: $this->company,
            region: $this->region,
            data: $data,
        );
    }

    private function setupData(): array
    {
        return [
            'token_url' => self::DOMEX_TOKEN_URL,
            'base_url' => self::DOMEX_API_HOST . '/',
            'client_id' => 'client-1',
            'client_secret' => $this->secret,
            'username' => 'cabinet-user',
            'password' => $this->password,
        ];
    }
}
