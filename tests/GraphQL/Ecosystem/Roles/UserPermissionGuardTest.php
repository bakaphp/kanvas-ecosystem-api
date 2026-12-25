<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem\Roles;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\AccessControlList\Support\RoleChangeGuard;
use Kanvas\Apps\Models\Apps;
use Kanvas\Users\Models\Users;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\TestCase;
use Tests\Traits\ActsAsAppOwner;

final class UserPermissionGuardTest extends TestCase
{
    use ActsAsAppOwner;
    use DatabaseTransactions;

    private Apps $currentApp;
    private Users $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->currentApp = app(Apps::class);
        $this->member = $this->createUser();
        Bouncer::sync($this->member)->roles([RolesEnums::USER->value]);
        Bouncer::refreshFor($this->member);
    }

    public function testAnAppWidePermissionIsOnlyGivenBySomeoneWhoHasIt(): void
    {
        $target = $this->createUser();
        $this->grant($this->member, $target, 'invite-users');
        Bouncer::allow($this->member)->to('view-all-orders');
        Bouncer::refreshFor($this->member);
        $this->grant($this->member, $target, 'view-all-orders');

        $this->expectException(AuthorizationException::class);
        $this->grant($this->member, $target, 'view-all-user-profile');
    }

    public function testAPermissionChangeCountsRightAway(): void
    {
        $user = auth()->user();
        $permission = 'test-' . uniqid();
        $this->assertFalse($user->can($permission));

        foreach (['givePermissionToUser' => true, 'removePermissionToUser' => false] as $mutation => $allowed) {
            $this->graphQL(
                "mutation (\$userId: ID!, \$permission: String!) {
                    {$mutation}(userId: \$userId, permission: \$permission)
                }",
                ['userId' => $user->getId(), 'permission' => $permission]
            )->assertGraphQLErrorFree();

            $this->assertSame($allowed, $user->can($permission), $mutation);
        }
    }

    public function testAnAppOwnerGivesAnyPermission(): void
    {
        $this->expectNotToPerformAssertions();

        $this->grant($this->actingAsAppOwner(), $this->member, 'view-all-user-profile');
    }

    public function testOnlyAnAppOwnerChangesAnOwnersPermissions(): void
    {
        $owner = $this->actingAsAppOwner();

        $this->expectException(AuthorizationException::class);
        RoleChangeGuard::assertCanRemovePermission($this->member, $owner, $this->currentApp);
    }

    private function grant(Users $actor, Users $target, string $permission): void
    {
        RoleChangeGuard::assertCanGrantPermission(
            $actor,
            $target,
            $permission,
            $this->currentApp
        );
    }
}
