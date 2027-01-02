<?php

declare(strict_types=1);

namespace Tests\Guild\Integration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Factories\PeopleFactory;
use Kanvas\Guild\Customers\Models\People;
use Tests\TestCase;

final class PeopleSearchableAppIdTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'social'];

    public function testAPersonSavedBeforeTheAppColumnIsIndexedUnderTheCurrentApp(): void
    {
        $people = $this->createPeople();

        DB::connection('crm')->table('peoples')->where('id', $people->getId())->update(['apps_id' => null]);

        $this->assertSame(app(Apps::class)->getId(), $people->fresh()->toSearchableArray()['apps_id']);
    }

    public function testTheAppIdIsIndexedAsAnInteger(): void
    {
        $people = $this->createPeople();
        $people->apps_id = (string) $people->apps_id;

        $this->assertSame(app(Apps::class)->getId(), $people->toSearchableArray()['apps_id']);
    }

    private function createPeople(): People
    {
        $user = auth()->user();

        return PeopleFactory::new()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($user->getCurrentCompany()->getId())
            ->withUserId($user->getId())
            ->create();
    }
}
