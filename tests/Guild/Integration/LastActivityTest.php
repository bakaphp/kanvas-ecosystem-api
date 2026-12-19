<?php

declare(strict_types=1);

namespace Tests\Guild\Integration;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Actions\RecordPeopleNoteAction;
use Kanvas\Guild\Customers\Factories\PeopleFactory;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Deals\Actions\RecordDealNoteAction;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Organizations\Actions\RecordOrganizationNoteAction;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Social\Messages\Models\AppModuleMessage;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

final class LastActivityTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'crm', 'social'];

    public function testANoteOnEachRecordStampsLastActivityAndLeavesUpdatedAtAlone(): void
    {
        $lead = Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), $this->company()->getId())
            ->create();
        $deal = Deal::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($this->company()->getId())
            ->create();
        $person = $this->seedPerson();
        $organization = $this->seedOrganization();

        $notes = [
            [$lead, fn () => new RecordLeadNoteAction($lead)->execute('Called, demo booked.', 'note', $this->user())],
            [$deal, fn () => new RecordDealNoteAction($deal)->execute('Pricing sent.', 'note', $this->user())],
            [$person, fn () => new RecordPeopleNoteAction($person)->execute('Prefers WhatsApp.', 'note', $this->user())],
            [$organization, fn () => new RecordOrganizationNoteAction($organization)->execute('NDA pending.', 'note', $this->user())],
        ];

        foreach ($notes as [$record, $writeNote]) {
            $editedAt = Carbon::now()->subDays(3)->startOfSecond();
            $this->setUpdatedAt($record, $editedAt);

            $this->assertNotNull($writeNote(), $record::class . ' note was not written');

            $record->refresh();

            $this->assertNotNull($record->last_activity_at, $record::class . ' did not record the note');
            $this->assertTrue($record->last_activity_at->gt(Carbon::now()->subMinute()));
            $this->assertSame(
                $editedAt->toDateTimeString(),
                $record->updated_at->toDateTimeString(),
                $record::class . ': a note must not count as an edit of the record',
            );
        }
    }

    public function testAnEditStampsLastActivityAndANoOpSaveDoesNot(): void
    {
        $lead = Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), $this->company()->getId())
            ->create();
        $lastWeek = Carbon::now()->subWeek()->startOfSecond();
        Lead::query()->whereKey($lead->getId())->toBase()->update(['last_activity_at' => $lastWeek]);

        $lead->refresh()->save();
        $this->assertSame($lastWeek->toDateTimeString(), $lead->refresh()->last_activity_at->toDateTimeString());

        $lead->title = 'Renamed ' . uniqid();
        $lead->save();
        $this->assertTrue($lead->refresh()->last_activity_at->gt(Carbon::now()->subMinute()));
    }

    public function testAMessageUnderTheLegacyPeopleNamespaceStampsThePerson(): void
    {
        $person = $this->seedPerson();

        AppModuleMessage::create([
            'message_id' => random_int(100000000, 999999999),
            'message_types_id' => 0,
            'apps_id' => $person->apps_id,
            'companies_id' => $person->companies_id,
            'system_modules' => SystemModules::getLegacyNamespace(People::class),
            'entity_id' => $person->getId(),
            'is_deleted' => 0,
        ]);

        $this->assertNotNull($person->refresh()->last_activity_at);
    }

    public function testLastActivityNeverMovesBackward(): void
    {
        $lead = Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), $this->company()->getId())
            ->create();
        $latest = Carbon::now()->startOfSecond();

        $this->stamp($lead, $latest);
        $this->stamp($lead, $latest->copy()->subDay());

        $this->assertSame($latest->toDateTimeString(), $lead->refresh()->last_activity_at->toDateTimeString());
    }

    public function testActivityFromAnotherAppIsIgnored(): void
    {
        $lead = Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), $this->company()->getId())
            ->create();

        $created = $lead->refresh()->last_activity_at;

        $this->stamp($lead, Carbon::now()->addHour(), appsId: $lead->apps_id + 1000);

        $this->assertEquals($created, $lead->refresh()->last_activity_at);
    }

    public function testActivityFromAnotherCompanyIsIgnored(): void
    {
        $lead = Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), $this->company()->getId())
            ->create();

        $created = $lead->refresh()->last_activity_at;

        $this->stamp($lead, Carbon::now()->addHour(), companiesId: $lead->companies_id + 1000);

        $this->assertEquals($created, $lead->refresh()->last_activity_at);
    }

    private function stamp(Model $record, Carbon $at, ?int $appsId = null, ?int $companiesId = null): void
    {
        $record::recordActivity(
            $record->getId(),
            $appsId ?? $record->apps_id,
            $companiesId ?? $record->companies_id,
            $at,
        );
    }

    private function setUpdatedAt(Model $record, Carbon $at): void
    {
        $record::query()
            ->whereKey($record->getKey())
            ->toBase()
            ->update(['updated_at' => $at, 'last_activity_at' => $at]);
    }

    private function user(): Users
    {
        return auth()->user();
    }

    private function company(): Companies
    {
        return $this->user()->getCurrentCompany();
    }

    private function seedPerson(): People
    {
        /** @var People $person */
        $person = PeopleFactory::new()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($this->company()->getId())
            ->withUserId($this->user()->getId())
            ->create();

        return $person;
    }

    private function seedOrganization(): Organization
    {
        return Organization::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company()->getId(),
            'users_id' => $this->user()->getId(),
            'name' => 'Activity Corp ' . uniqid(),
            'address' => '',
            'total_employees' => 0,
        ]);
    }
}
