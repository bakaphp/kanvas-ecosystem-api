<?php

declare(strict_types=1);

namespace Tests\Event\Integration;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Movipass\Enums\MovipassRolesEnum;
use Kanvas\Event\Participants\Models\ParticipantPass;
use Kanvas\Event\Reports\Services\EventReportAccess;
use Kanvas\Event\Support\Setup;
use Kanvas\Regions\Models\Regions;
use Kanvas\Users\Models\Users;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\Event\Concerns\BuildsInviteOnlyParking;
use Tests\GraphQL\Inventory\Traits\InventoryCases;
use Tests\TestCase;

class SponsorAccessTest extends TestCase
{
    use BuildsInviteOnlyParking;
    use DatabaseTransactions;
    use InventoryCases;

    protected $apps;
    protected $user;
    protected $company;
    protected $region;
    protected array $days;

    protected function connectionsToTransact(): array
    {
        return [null, 'event'];
    }

    public function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->apps = app(Apps::class);
        $this->user = Auth::user();
        $this->company = $this->user->getCurrentCompany();
        $this->region = Regions::getDefault($this->company, $this->apps);
        $this->company->timezone = 'UTC';
        $this->company->saveOrFail();

        new Setup($this->apps, $this->user, $this->company)->run();

        $this->days = $this->buildInviteOnlyParking(days: 2, capacity: 5);
        $this->flushAttempts();
    }

    protected function tearDown(): void
    {
        $this->flushAttempts();

        parent::tearDown();
    }

    public function testStatsCountCodesUsesAndBookingsPerDay(): void
    {
        $this->issueEventCode(uses: 2);
        $this->issueEventCode(uses: 1);
        $code = $this->issueEventCode(uses: 2);
        $this->bookWithInvite($this->days[0]['slot'], $code);
        $this->flushAttempts();
        $this->bookWithInvite($this->days[1]['slot'], $code);

        $response = $this->inviteStats();

        $this->assertNull($response->json('errors'), json_encode($response->json('errors')));
        $this->assertSame([
            'codes_issued' => 3,
            'uses_issued' => 5,
            'uses_redeemed' => 2,
            'days' => [
                ['date' => $this->days[0]['version']->start_at->toDateString(), 'bookings' => 1],
                ['date' => $this->days[1]['version']->start_at->toDateString(), 'bookings' => 1],
            ],
        ], $response->json('data.eventInviteStats'));
    }

    public function testRevokedCodesAreNotCounted(): void
    {
        $this->issueEventCode(uses: 1);
        $this->issueEventCode(uses: 1);
        ParticipantPass::where('event_id', $this->gatedEvent->getId())
            ->orderBy('id')
            ->first()
            ->update(['revoked_at' => now()]);

        $this->assertSame(1, $this->inviteStats()->json('data.eventInviteStats.codes_issued'));
    }

    public function testCodesOfAnotherCompanyAreNeverCounted(): void
    {
        $this->issueEventCode(uses: 1);
        $this->issueEventCode(uses: 1);
        $otherCompany = Companies::factory()->create();
        ParticipantPass::where('event_id', $this->gatedEvent->getId())
            ->orderBy('id')
            ->first()
            ->update(['companies_id' => $otherCompany->getId()]);

        $this->assertSame(1, $this->inviteStats()->json('data.eventInviteStats.codes_issued'));
    }

    public function testAnEventOfAnotherCompanyIsNotFound(): void
    {
        $otherCompany = Companies::factory()->create();
        $this->gatedEvent->update(['companies_id' => $otherCompany->getId()]);

        $this->assertNotNull($this->inviteStats()->json('errors'));
    }

    public function testTheSponsorRoleCanReadTheReportsAndNothingElse(): void
    {
        Artisan::call('kanvas:movipass-setup-roles', ['app_id' => $this->apps->getId()]);
        $sponsor = $this->makeUserWithRole(MovipassRolesEnum::SPONSOR->value);
        $stranger = $this->makeUserWithRole(null);

        $this->actingAs($sponsor, 'api');
        EventReportAccess::authorizeStats($sponsor);
        EventReportAccess::authorizeBookings($sponsor);
        $this->assertFalse($sponsor->isAdmin());
        $this->assertTrue($sponsor->can('view-event-reports'));
        $this->assertFalse($sponsor->can('validate-pass'));
        $this->assertFalse($sponsor->can('wallet-recharge'));
        $this->assertFalse($sponsor->can('update-orders'));

        $this->actingAs($stranger, 'api');
        $this->expectException(AuthorizationException::class);
        EventReportAccess::authorizeStats($stranger);
    }

    public function testTheSponsorCannotGenerateCodesOrChangeCapacity(): void
    {
        Queue::fake();
        Artisan::call('kanvas:movipass-setup-roles', ['app_id' => $this->apps->getId()]);
        $sponsor = $this->makeUserWithRole(MovipassRolesEnum::SPONSOR->value);
        $this->actingAs($sponsor, 'api');

        $generate = $this->graphQL(
            'mutation { generateEventInviteCodes(input: { event_id: ' . $this->gatedEvent->getId() . ', quantity: 5 }) { queued } }'
        );
        $capacity = $this->graphQL(
            'mutation { updateTimeSlotCapacity(id: ' . $this->days[0]['slot']->id . ', capacity: 9) { id } }'
        );

        $this->assertNotNull($generate->json('errors'));
        $this->assertNotNull($capacity->json('errors'));
        $this->assertSame(5, $this->days[0]['slot']->refresh()->initial_capacity);
    }

    public function testTheParkingManagerManagesTheEventWithoutBeingAdmin(): void
    {
        Queue::fake();
        Artisan::call('kanvas:movipass-setup-roles', ['app_id' => $this->apps->getId()]);
        $manager = $this->makeUserWithRole(MovipassRolesEnum::PARKING_MANAGER->value);
        $this->company->associateUser($manager, true, $this->company->defaultBranch);
        $manager->default_company = $this->company->getId();
        $manager->saveOrFail();
        $this->actingAs($manager, 'api');

        $capacity = $this->graphQL(
            'mutation { updateTimeSlotCapacity(id: ' . $this->days[0]['slot']->id . ', capacity: 9) { id initial_capacity } }'
        );
        $generate = $this->graphQL(
            'mutation { generateEventInviteCodes(input: { event_id: ' . $this->gatedEvent->getId() . ', quantity: 5 }) { queued } }'
        );
        $codes = $this->graphQL(
            'query { eventInviteCodes(event_id: ' . $this->gatedEvent->getId() . ', first: 10) { paginatorInfo { total } } }'
        );

        $this->assertFalse($manager->isAdmin());
        $this->assertNull($capacity->json('errors'), (string) $capacity->getContent());
        $this->assertSame(9, $this->days[0]['slot']->refresh()->initial_capacity);
        $this->assertNull($generate->json('errors'), (string) $generate->getContent());
        $this->assertNull($codes->json('errors'), (string) $codes->getContent());
    }

    public function testTheSponsorListsCodesButCannotRevokeThemOrImportGuests(): void
    {
        Queue::fake();
        Artisan::call('kanvas:movipass-setup-roles', ['app_id' => $this->apps->getId()]);
        $code = $this->issueEventCode(uses: 2);
        $this->issueEventCode(uses: 1);
        $sponsor = $this->makeUserWithRole(MovipassRolesEnum::SPONSOR->value);
        $this->company->associateUser($sponsor, true, $this->company->defaultBranch);
        $sponsor->default_company = $this->company->getId();
        $sponsor->saveOrFail();
        $this->actingAs($sponsor, 'api');

        $codes = $this->graphQL(
            'query { eventInviteCodes(event_id: ' . $this->gatedEvent->getId() . ', first: 10) { paginatorInfo { total } } }'
        );
        $revoke = $this->graphQL(
            'mutation { revokeEventInviteCode(event_id: ' . $this->gatedEvent->getId() . ', code: "' . $code . '") { code } }'
        );
        $import = $this->graphQL(
            'mutation { importEventParticipants(input: { event_version_id: ' . $this->days[0]['version']->getId() . ', rows: [{ email: "guest@example.test" }] }) { queued } }'
        );

        $this->assertFalse($sponsor->isAdmin());
        $this->assertNull($codes->json('errors'), (string) $codes->getContent());
        $this->assertSame(2, $codes->json('data.eventInviteCodes.paginatorInfo.total'));
        $this->assertNotNull($revoke->json('errors'));
        $this->assertNotNull($import->json('errors'));
        $this->assertNull(ParticipantPass::where('event_id', $this->gatedEvent->getId())->whereNotNull('revoked_at')->first());
    }

    private function makeUserWithRole(?string $role): Users
    {
        $user = Users::factory()->create(['email' => 'sponsor-' . uniqid() . '@example.test']);
        Bouncer::scope()->to(RolesEnums::getScope($this->apps));

        if ($role !== null) {
            Bouncer::assign($role)->to($user);
        }

        Bouncer::refreshFor($user);

        return $user;
    }

    private function inviteStats(): TestResponse
    {
        return $this->graphQL('
            query stats($event_id: ID!) {
                eventInviteStats(event_id: $event_id) { codes_issued uses_issued uses_redeemed days { date bookings } }
            }
        ', ['event_id' => (string) $this->gatedEvent->getId()], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
            'X-Kanvas-App' => $this->apps->key,
        ]);
    }

    private function flushAttempts(): void
    {
        RateLimiter::clear('invite-code:user:' . $this->user->getId());
        RateLimiter::clear('invite-code:ip:127.0.0.1');
    }
}
