<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use Baka\Contracts\CompanyInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmCatalogRef;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmCustomer;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmLeadInfo;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmSalesperson;
use Kanvas\Connectors\SalesAssist\Enums\CrmTypeEnum;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Services\VinSolutionCrmDriver;
use Kanvas\Users\Models\UserConfig;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class VinSolutionCrmDriverTest extends TestCase
{
    use DatabaseTransactions;
    use MockeryPHPUnitIntegration;

    protected $connectionsToTransact = [null, 'ecosystem'];

    public function testTheTypeBuildsTheDriverAndItsFields(): void
    {
        $driver = CrmTypeEnum::from('vinsolutions')->driver();

        $this->assertInstanceOf(VinSolutionCrmDriver::class, $driver);
        $this->assertSame(CrmTypeEnum::VINSOLUTIONS, $driver->type());
        $this->assertSame('VIN_SOLUTION_CONTACT', $driver->clientIdField());
        $this->assertSame('VIN_SOLUTION_LEADS', $driver->leadIdField());
        $this->assertTrue($driver->canCreate());
        $this->assertSame([], $driver->customerCustomFields(new CrmCustomer(firstname: 'Ana')));
        $this->assertSame([], $driver->leadCustomFields(new CrmLeadInfo(status: 'ACTIVE')));
    }

    public function testADealerIdMakesTheCompanyConfigured(): void
    {
        $driver = new VinSolutionCrmDriver();

        $this->assertTrue($driver->isConfigured($this->companyWith('1234')));
        $this->assertFalse($driver->isConfigured($this->companyWith(null)));
        $this->assertFalse($driver->isConfigured($this->companyWith('')));
    }

    public function testTheOwnerIsTheUserLinkedToTheVinSolutionsId(): void
    {
        $driver = new VinSolutionCrmDriver();
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        $vinUserId = (string) random_int(100000000, 999999999);

        $this->assertNull($driver->resolveOwnerId(new CrmSalesperson(id: $vinUserId), $company));

        UserConfig::query()->updateOrInsert(
            ['users_id' => $user->getId(), 'name' => ConfigurationEnum::getUserKey($company, $user)],
            ['value' => $vinUserId]
        );

        $otherCompany = new Companies();
        $otherCompany->id = $company->getId() + 1;

        $this->assertSame($user->getId(), $driver->resolveOwnerId(new CrmSalesperson(id: $vinUserId), $company));
        $this->assertNull($driver->resolveOwnerId(new CrmSalesperson(id: $vinUserId), $otherCompany));
        $this->assertNull($driver->resolveOwnerId(new CrmSalesperson(), $company));
        $this->assertNull($driver->resolveOwnerId(null, $company));
        $this->assertSame($user->getId(), $driver->fallbackOwnerId($user));
    }

    #[DataProvider('types')]
    public function testTypeAndStatusUseThePullNames(string $id, string $pageName, string $expected): void
    {
        $type = new CrmCatalogRef($id, $pageName);

        $this->assertSame($expected, new VinSolutionCrmDriver()->resolveTypeName($type));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function types(): array
    {
        return [
            'internet' => ['1', 'Internet', 'INTERNET'],
            'two words' => ['2', 'Walk-in', 'WALK_IN'],
            'referral' => ['9', 'Referral', 'REFERRAL'],
            'an id not in the list' => ['99', 'Fleet', 'FLEET'],
        ];
    }

    public function testTheStatusIsWrittenAsThePullWritesIt(): void
    {
        $driver = new VinSolutionCrmDriver();

        $this->assertSame('Active', $driver->resolveStatusName('ACTIVE'));
        $this->assertNull($driver->resolveStatusName(null));
        $this->assertNull($driver->resolveTypeName(null));
    }

    public function testASourceKeepsItsVinSolutionsId(): void
    {
        $driver = new VinSolutionCrmDriver();

        $this->assertSame('106', $driver->sourceDescription(new CrmCatalogRef('106', 'Drive By')));
        $this->assertNull($driver->sourceDescription(null));
    }

    private function companyWith(?string $dealerId): CompanyInterface
    {
        $company = Mockery::mock(CompanyInterface::class);
        $company->shouldReceive('get')->with(CustomFieldEnum::COMPANY->value)->andReturn($dealerId);

        return $company;
    }
}
