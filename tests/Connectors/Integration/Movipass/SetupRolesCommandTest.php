<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Movipass;

use Bouncer;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\AccessControlList\Models\Role;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Movipass\Enums\MovipassRolesEnum;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

final class SetupRolesCommandTest extends TestCase
{
    private Apps $kanvasApp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $this->artisan('kanvas:movipass-setup-roles', ['app_id' => $this->kanvasApp->getId()])->assertSuccessful();
        Bouncer::scope()->to(RolesEnums::getScope($this->kanvasApp));
    }

    public function testParkingRolesExistWithTheirGrants(): void
    {
        $manager = $this->abilitiesOf(MovipassRolesEnum::PARKING_MANAGER);
        $operator = $this->abilitiesOf(MovipassRolesEnum::PARKING_OPERATOR);

        foreach (['list-orders', 'view-order', 'update-orders', 'correct-plate', 'add-observations', 'associate-payment', 'relocate'] as $shared) {
            $this->assertContains($shared, $manager);
            $this->assertContains($shared, $operator);
        }

        foreach (['configure-company', 'order-reports', 'cancel-orders', 'adjust-amount', 'download-orders'] as $managerOnly) {
            $this->assertContains($managerOnly, $manager);
            $this->assertNotContains($managerOnly, $operator);
        }

        foreach (['wallet-configure', 'recharge-bulk', 'admin-reverse-transition'] as $neither) {
            $this->assertNotContains($neither, $manager);
            $this->assertNotContains($neither, $operator);
        }
    }

    public function testInsurerRoleOnlyReadsOrdersAndReports(): void
    {
        $insurer = $this->abilitiesOf(MovipassRolesEnum::INSURER);

        foreach (['list-orders', 'view-order', 'order-reports'] as $granted) {
            $this->assertContains($granted, $insurer);
        }

        foreach (['update-orders', 'cancel-orders', 'download-orders', 'configure-company', 'adjust-amount', 'wallet-view'] as $denied) {
            $this->assertNotContains($denied, $insurer);
        }
    }

    public function testOnlyOperationsIsGrantedPaymentValidation(): void
    {
        foreach (MovipassRolesEnum::cases() as $role) {
            $this->assertSame(
                $role === MovipassRolesEnum::OPERATIONS,
                in_array('validate-payments', $this->abilitiesOf($role), true),
                $role->value
            );
        }
    }

    public function testRerunRevokesAGrantThatLeftTheMatrix(): void
    {
        Bouncer::allow(MovipassRolesEnum::PARKING_OPERATOR->value)->to('wallet-configure');
        $this->assertContains('wallet-configure', $this->abilitiesOf(MovipassRolesEnum::PARKING_OPERATOR));

        $this->artisan('kanvas:movipass-setup-roles', ['app_id' => $this->kanvasApp->getId()])->assertSuccessful();
        Bouncer::scope()->to(RolesEnums::getScope($this->kanvasApp));

        $this->assertNotContains('wallet-configure', $this->abilitiesOf(MovipassRolesEnum::PARKING_OPERATOR));
    }

    public function testRerunRenamesTheLegacyEventViewerRoleKeepingItsUsers(): void
    {
        $scope = RolesEnums::getScope($this->kanvasApp);
        $sponsor = Bouncer::role()->where('name', MovipassRolesEnum::SPONSOR->value)
            ->where('scope', $scope)
            ->firstOrFail();
        $sponsor->update(['name' => 'EventViewer', 'title' => 'EventViewer']);
        $bankUser = Users::factory()->create(['email' => 'bank-' . uniqid() . '@example.test']);
        Bouncer::assign('EventViewer')->to($bankUser);

        $this->artisan('kanvas:movipass-setup-roles', ['app_id' => $this->kanvasApp->getId()])->assertSuccessful();
        Bouncer::scope()->to($scope);
        Bouncer::refreshFor($bankUser);

        $this->assertFalse(Bouncer::role()->where('name', 'EventViewer')->where('scope', $scope)->exists());
        $this->assertSame(
            $sponsor->getKey(),
            Bouncer::role()->where('name', MovipassRolesEnum::SPONSOR->value)->where('scope', $scope)->firstOrFail()->getKey()
        );
        $this->assertTrue(Bouncer::is($bankUser)->a(MovipassRolesEnum::SPONSOR->value));
        $this->assertContains('view-event-reports', $this->abilitiesOf(MovipassRolesEnum::SPONSOR));
    }

    public function testGrantsStayReadableAfterSomethingSwapsTheRoleModel(): void
    {
        $registeredRoleModel = get_class(Bouncer::role());
        Bouncer::useRoleModel(Role::class);

        try {
            $this->assertContains('list-orders', $this->abilitiesOf(MovipassRolesEnum::PARKING_MANAGER));
        } finally {
            Bouncer::useRoleModel($registeredRoleModel);
        }
    }

    /**
     * Read through `Bouncer::role()`, never `Silber\Bouncer\Database\Role` directly. Anything that
     * calls `Bouncer::useRoleModel()` — `CreateRoleAction` does — rewrites Eloquent's morph map
     * process-wide, so Silber's own class stops resolving to the `roles` alias the grants were
     * written under and every ability read comes back empty.
     */
    private function abilitiesOf(MovipassRolesEnum $role): array
    {
        return Bouncer::role()->where('name', $role->value)
            ->where('scope', RolesEnums::getScope($this->kanvasApp))
            ->firstOrFail()
            ->getAbilities()
            ->pluck('name')
            ->all();
    }
}
