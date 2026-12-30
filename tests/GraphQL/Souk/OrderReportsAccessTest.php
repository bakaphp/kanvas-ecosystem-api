<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Enums\AppSettingsEnums;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\TestCase;

/**
 * Serial: it rewrites an app setting every parallel process reads.
 */
#[Group('serial')]
final class OrderReportsAccessTest extends TestCase
{
    private const string REFUSED = 'Only an admin can read the order reports of this app.';

    private mixed $mainCompanyId;
    private mixed $globalBranchId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mainCompanyId = app(Apps::class)->get('B2B_MAIN_COMPANY_ID');
        app(Apps::class)->del('B2B_MAIN_COMPANY_ID');
        $this->globalBranchId = app(Apps::class)->get($this->globalBranchKey());
    }

    protected function tearDown(): void
    {
        if ($this->mainCompanyId !== null) {
            app(Apps::class)->set('B2B_MAIN_COMPANY_ID', $this->mainCompanyId);
        }

        if ($this->globalBranchId !== null) {
            app(Apps::class)->set($this->globalBranchKey(), $this->globalBranchId);
        } else {
            app(Apps::class)->del($this->globalBranchKey());
        }

        parent::tearDown();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function reportProvider(): array
    {
        $range = 'startDate: "2020-01-01", endDate: "2020-01-02"';

        return [
            'orderStats' => ["{ orderStats(input: { {$range} }) { currentCount } }"],
            'orderPaymentStats' => ["{ orderPaymentStats(input: { {$range} }) { currentCount } }"],
            'exportOrderPayments' => ["{ exportOrderPayments(input: { {$range} }, format: EXCEL) { status } }"],
            'exportPaymentsFinancialReport' => ["{ exportPaymentsFinancialReport(input: { {$range} }) { status } }"],
        ];
    }

    #[DataProvider('reportProvider')]
    public function testACustomerCannotReadTheAppsOrders(string $query): void
    {
        $customer = $this->createUser();
        Bouncer::sync($customer)->roles([RolesEnums::USER->value]);
        Bouncer::refreshFor($customer);
        $this->assertFalse($customer->isAdmin());
        $this->actingAs($customer, 'api');

        $this->graphQL($query)->assertGraphQLErrorMessage(self::REFUSED);
    }

    #[DataProvider('reportProvider')]
    public function testAReportsRoleReadsThemInTheAppsCompany(string $query): void
    {
        $member = $this->memberWith('order-reports');
        $this->makeAppCompanyOf($member);

        $this->graphQL($query)->assertGraphQLErrorFree();
    }

    #[DataProvider('reportProvider')]
    public function testAReportsRoleInAnotherCompanyIsRefused(string $query): void
    {
        $this->makeAppCompanyOf($this->createUser());
        $this->memberWith('order-reports');

        $this->graphQL($query)->assertGraphQLErrorMessage(self::REFUSED);
    }

    #[DataProvider('reportProvider')]
    public function testACustomerInTheAppsCompanyIsRefused(string $query): void
    {
        $this->makeAppCompanyOf($this->memberWith());

        $this->graphQL($query)->assertGraphQLErrorMessage(self::REFUSED);
    }

    public function testAnAdminStillReadsThem(): void
    {
        $this->graphQL(self::reportProvider()['orderStats'][0])->assertGraphQLErrorFree();
    }

    #[DataProvider('reportProvider')]
    public function testABadPeriodIsAValidationError(string $query): void
    {
        $this->graphQL(str_replace('"2020-01-01"', '"probe"', $query))
            ->assertGraphQLErrorMessage('The startDate is not a valid date.');
        $this->graphQL(str_replace('startDate:', 'timezone: "Nowhere", startDate:', $query))
            ->assertGraphQLErrorMessage('The timezone is not valid.');
    }

    private function memberWith(?string $ability = null): Users
    {
        $member = $this->createUser();
        Bouncer::sync($member)->roles([RolesEnums::USER->value]);

        if ($ability !== null) {
            Bouncer::allow($member)->to($ability);
        }

        Bouncer::refreshFor($member);
        $this->assertFalse($member->isAdmin());
        $this->actingAs($member, 'api');

        return $member;
    }

    private function makeAppCompanyOf(Users $user): void
    {
        app(Apps::class)->set(
            $this->globalBranchKey(),
            $user->getCurrentCompany()->defaultBranch()->firstOrFail()->getId()
        );
    }

    private function globalBranchKey(): string
    {
        return AppSettingsEnums::GLOBAL_USER_REGISTRATION_ASSIGN_GLOBAL_COMPANY->getValue();
    }
}
