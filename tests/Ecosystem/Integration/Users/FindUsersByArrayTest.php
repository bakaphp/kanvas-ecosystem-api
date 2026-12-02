<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Users;

use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Repositories\UsersRepository;
use Tests\TestCase;

final class FindUsersByArrayTest extends TestCase
{
    public function testUsersOfTheAppAreFound(): void
    {
        $first = $this->createUser();
        $second = $this->createUser();

        $found = UsersRepository::findUsersByArray([$first->getId(), $second->getId()], app(Apps::class));

        $this->assertEqualsCanonicalizing(
            [$first->getId(), $second->getId()],
            $found->pluck('id')->all()
        );
    }

    public function testAUserRemovedFromTheAppIsNotFound(): void
    {
        $member = $this->createUser();
        $former = $this->createUser();
        $this->removeFromTheApp($former);

        $found = UsersRepository::findUsersByArray([$member->getId(), $former->getId()], app(Apps::class));

        $this->assertSame([$member->getId()], $found->pluck('id')->all());
    }

    public function testAUserRemovedFromTheAppIsNotFoundByUuid(): void
    {
        $former = $this->createUser();
        $this->removeFromTheApp($former);

        $this->assertTrue(UsersRepository::findAppUsersByUuids([$former->uuid], app(Apps::class))->isEmpty());
    }

    private function removeFromTheApp(Users $user): void
    {
        $removed = DB::table('users_associated_apps')
            ->where('users_id', $user->getId())
            ->where('apps_id', app(Apps::class)->getId())
            ->update(['is_deleted' => 1]);

        $this->assertGreaterThan(0, $removed);
    }
}
