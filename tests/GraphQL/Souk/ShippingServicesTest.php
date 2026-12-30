<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Dhl\Enums\DhlProductEnum;
use Kanvas\Souk\Shipping\Actions\ListShippingServicesAction;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingService;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRule;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Models\Integrations;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\Souk\Concerns\ImportsShippingRateCards;
use Tests\TestCase;

final class ShippingServicesTest extends TestCase
{
    use DatabaseTransactions;
    use ImportsShippingRateCards;

    protected $connectionsToTransact = [null, 'commerce', 'ecosystem', 'workflow'];

    public function testTheCatalogListsTheCompanyRateCardServicesOnly(): void
    {
        $company = Companies::factory()->create();
        $other = Companies::factory()->create();
        $this->importRateCards($company, $this->rateCards('inposdom', ['ems' => 'EMS', 'certificado' => 'Correo Certificado']));
        $this->importRateCards($other, $this->rateCards('fedex', ['ground' => 'Ground']));

        $codes = $this->codes(new ListShippingServicesAction(app(Apps::class), $company)->execute());

        $this->assertSame(['inposdom:certificado', 'inposdom:ems'], $codes);
    }

    public function testAServiceARuleCannotNameIsLeftOut(): void
    {
        $company = Companies::factory()->create();
        $this->importRateCards($company, $this->rateCards('inposdom', ['ems' => 'EMS', 'ground saver' => 'Ground Saver']));

        $codes = $this->codes(new ListShippingServicesAction(app(Apps::class), $company)->execute());

        $this->assertSame(['inposdom:ems'], $codes);
    }

    public function testACodeEndingInANewlineOrHoldingANulIsNotValid(): void
    {
        $this->assertTrue(ShippingService::isValidCode('inposdom:ems'));
        $this->assertFalse(ShippingService::isValidCode("inposdom:ems\n"));
        $this->assertFalse(ShippingService::isValidCode("inposdom:e\0ms"));
    }

    public function testAnActiveDhlIntegrationAddsTheDhlProducts(): void
    {
        $company = Companies::factory()->create();
        $this->connectDhl($company);

        $codes = $this->codes(new ListShippingServicesAction(app(Apps::class), $company)->execute());

        $this->assertSame(
            array_map(fn (DhlProductEnum $product): string => 'dhl:' . $product->value, DhlProductEnum::cases()),
            $codes
        );
    }

    public function testAnInactiveDhlIntegrationListsNoDhlProducts(): void
    {
        $company = Companies::factory()->create();
        $this->connectDhl($company, active: false);

        $this->assertSame([], new ListShippingServicesAction(app(Apps::class), $company)->execute());
    }

    public function testTheQueryAnswersForTheUserCompany(): void
    {
        $apps = app(Apps::class);
        Bouncer::scope()->to(RolesEnums::getScope($apps, global: true));
        Bouncer::assign('Admins')->to(auth()->user());
        Bouncer::allow('Admins')->to('view', FreeShippingRule::class);
        Bouncer::allow('Admins')->to('view-module-commerce');
        $this->importRateCards(
            auth()->user()->getCurrentCompany(),
            $this->rateCards('inposdom', ['ems' => 'EMS'])
        );

        $this->graphQL('query { shippingServices { provider service_code service_name } }')
            ->assertJsonFragment(['provider' => 'inposdom', 'service_code' => 'ems', 'service_name' => 'EMS']);
    }

    private function rateCards(string $provider, array $services): array
    {
        return [
            $provider => [
                'zones' => ['US' => 'z1'],
                'services' => array_map(fn (string $name): array => [
                    'name' => $name,
                    'currency' => 'USD',
                    'weight_unit' => 'kg',
                    'zones' => ['z1' => ['rates' => [['max_weight' => 1, 'amount' => 10]]]],
                ], $services),
            ],
        ];
    }

    private function codes(array $services): array
    {
        return array_map(fn (ShippingService $service): string => $service->code(), $services);
    }

    private function connectDhl(Companies $company, bool $active = true): void
    {
        $integration = Integrations::firstOrCreate(
            ['name' => IntegrationsEnum::DHL->value, 'apps_id' => 0],
            ['handler' => 'Kanvas\\Connectors\\Dhl\\Handlers\\DhlHandler']
        );

        $link = IntegrationsCompany::create([
            'companies_id' => $company->getId(),
            'integrations_id' => $integration->getId(),
            'status_id' => 1,
            'region_id' => 1,
        ]);
        $link->is_active = $active ? 1 : 0;
        $link->is_deleted = 0;
        $link->saveQuietly();
    }
}
