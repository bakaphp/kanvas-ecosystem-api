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
            $this->assertTrue($record->lastMovedAt()->eq($record->last_activity_at));
        }
    }

    public function testLastActivityNeverMovesBackward(): void
    {
        $lead = Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), $this->company()->getId())
            ->create();
        $latest = Carbon::now()->startOfSecond();

        Lead::recordActivity($lead->getId(), $lead->apps_id, $latest);
        Lead::recordActivity($lead->getId(), $lead->apps_id, $latest->copy()->subDay());

        $this->assertSame($latest->toDateTimeString(), $lead->refresh()->last_activity_at->toDateTimeString());
    }

    public function testActivityFromAnotherAppIsIgnored(): void
    {
        $lead = Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), $this->company()->getId())
            ->create();

        Lead::recordActivity($lead->getId(), $lead->apps_id + 1000, Carbon::now());

        $this->assertNull($lead->refresh()->last_activity_at);
    }

    public function testBackfillRestoresLastActivityFromAttachedNotes(): void
    {
        $lead = Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), $this->company()->getId())
            ->create();
        $note = new RecordLeadNoteAction($lead)->execute('Imported before the column existed.', 'note', $this->user());
        $this->assertNotNull($note);

        Lead::query()->whereKey($lead->getId())->toBase()->update(['last_activity_at' => null]);

        $this->artisan('guild:backfill-last-activity', [
            '--app' => $lead->apps_id,
            '--type' => 'Lead',
            '--from-id' => $lead->getId() - 1,
        ])->assertSuccessful();

        $this->assertNotNull($lead->refresh()->last_activity_at);
        $this->assertSame(
            Carbon::parse($note->appModuleMessage->created_at)->toDateTimeString(),
            $lead->last_activity_at->toDateTimeString(),
        );
    }

    private function setUpdatedAt(Model $record, Carbon $at): void
    {
        $record::query()->whereKey($record->getKey())->toBase()->update(['updated_at' => $at]);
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
