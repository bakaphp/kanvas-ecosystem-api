<?php

declare(strict_types=1);

namespace Tests\Connectors\Domex;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Domex\Enums\ConfigurationEnum;
use Kanvas\Connectors\Domex\Handlers\DomexHandler;
use Kanvas\Connectors\Domex\Providers\DomexShippingProvider;
use Kanvas\Locations\Models\Countries;
use Kanvas\Souk\Shipping\DataTransferObject\Parcel;
use Kanvas\Souk\Shipping\DataTransferObject\ShipmentRequest;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingQuote;
use Kanvas\Souk\Shipping\Providers\ShippingProviderFactory;
use Spatie\LaravelData\DataCollection;
use Tests\GraphQL\Inventory\Traits\InventoryCases;
use Tests\TestCase;

final class DomexShippingProviderTest extends TestCase
{
    use DatabaseTransactions;
    use InventoryCases;

    protected $connectionsToTransact = [null, 'workflow', 'commerce', 'inventory', 'ecosystem'];

    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->company = Companies::factory()->create();
    }

    public function testEachConfiguredServiceIsQuotedAtZeroInPesosForTheDominicanRepublic(): void
    {
        $this->company->set(ConfigurationEnum::SERVICES->value, [
            ['code' => '7', 'name' => 'Envío nacional'],
            ['code' => '9', 'name' => 'Entrega en sucursal'],
        ]);

        $quotes = $this->provider()->quote($this->request('do'));

        $this->assertSame(['7', '9'], array_map(fn (ShippingQuote $quote): string => $quote->serviceCode, $quotes));
        $this->assertSame([0.0, 0.0], array_map(fn (ShippingQuote $quote): float => $quote->amount, $quotes));
        $currencies = array_unique(array_map(fn (ShippingQuote $quote): string => $quote->currency, $quotes));
        $this->assertSame(['DOP'], array_values($currencies));
        $this->assertSame('Envío nacional', $this->provider()->services()[0]->serviceName);
    }

    public function testNothingIsOfferedAbroadOrWithoutServices(): void
    {
        $this->assertSame([], $this->provider()->quote($this->request('do')));

        $this->company->set(ConfigurationEnum::SERVICES->value, [['code' => '7', 'name' => 'Envío nacional']]);

        $this->assertSame([], $this->provider()->quote($this->request('us')));
    }

    public function testSetupStoresTheServicesTyped(): void
    {
        Http::fake(['https://login.iplus.tech/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600])]);

        new DomexHandler(
            app: app(Apps::class),
            company: $this->company,
            region: $this->createDefaultRegion($this->company, app(Apps::class), auth()->user()),
            data: [
                'client_id' => 'client-1',
                'client_secret' => 'secret-' . uniqid(),
                'username' => 'D01-TEST',
                'password' => 'password-' . uniqid(),
                'token_url' => 'https://login.iplus.tech/oauth2/token',
                'base_url' => 'https://api.iplus.tech/v2',
                'services' => ' 7:Envío nacional , 9 , :sin código',
            ],
        )->setup();

        $this->assertSame(
            [['code' => '7', 'name' => 'Envío nacional'], ['code' => '9', 'name' => '9']],
            ConfigurationEnum::services($this->company)
        );
    }

    public function testDomexIsRegisteredAsAnUnpricedProvider(): void
    {
        $this->assertContains(DomexShippingProvider::NAME, app(ShippingProviderFactory::API_PROVIDER_NAMES));
        $this->assertContains(DomexShippingProvider::NAME, ShippingProviderFactory::unpricedProviders());
    }

    private function provider(): DomexShippingProvider
    {
        return new DomexShippingProvider(app(Apps::class), $this->company);
    }

    private function request(string $country): ShipmentRequest
    {
        return new ShipmentRequest(
            destinationCountry: Countries::firstOrCreate(['code' => $country], ['name' => strtoupper($country)]),
            parcels: new DataCollection(Parcel::class, [new Parcel(weight: 1.0)]),
        );
    }
}
