<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Intras;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\CompanyScope;
use Kanvas\Connectors\Intras\Actions\PullEventsFromIntrasAction;
use Kanvas\Connectors\Intras\Actions\SyncSipgoRecordAction;
use Kanvas\Connectors\Intras\Enums\CustomFieldEnum;
use Kanvas\Connectors\Intras\Support\SipgoReference;
use Kanvas\Event\Events\Models\EventVersion;
use Kanvas\Event\Events\Models\EventVersionDate;
use PHPUnit\Framework\Attributes\Group;
use Tests\Connectors\Integration\Intras\Concerns\SeedsSipgoEventGraph;
use Tests\TestCase;

/**
 * SIPGO moves and deletes a version's dates; the Kanvas copy used to keep every date it ever imported.
 */
#[Group('serial')]
final class EventVersionDatesResyncTest extends TestCase
{
    use DatabaseTransactions;
    use SeedsSipgoEventGraph;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'crm', 'intelligence', 'social', 'event', 'workflow'];

    private Apps $kanvasApp;
    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $this->company = static::$cachedUser->getCurrentCompany();

        $this->createSipgoSchema();
        $this->pointIntrasAtScratchDatabase();
        $this->prepareKanvasForSipgoEvents($this->kanvasApp, $this->company);
    }

    protected function tearDown(): void
    {
        $this->company->del(CustomFieldEnum::INTRAS_AGENCY_ID->value);
        $this->restoreIntrasSettings();

        parent::tearDown();
    }

    public function testDatesDeletedInSipgoAreRemovedAndTheRangeShrinks(): void
    {
        $versionId = $this->seedVersionWithDates(['2026-07-01', '2026-07-02', '2026-07-03', '2026-11-04', '2026-11-05']);
        $this->sync($versionId);
        $this->assertSame(5, $this->liveDates($versionId)->count());

        $this->sipgo()->table('events_versions_dates')
            ->where('events_versions_id', $versionId)
            ->where('event_date', '<', '2026-11-01')
            ->update(['is_deleted' => 1]);
        $this->sync($versionId);

        $this->assertSame(['2026-11-04', '2026-11-05'], $this->liveDates($versionId)->map->getDate()->values()->all());

        $version = $this->version($versionId);
        $this->assertSame('2026-11-04', substr((string) $version->start_at, 0, 10));
        $this->assertSame('2026-11-05', substr((string) $version->end_at, 0, 10));
    }

    public function testAMovedTimeReplacesTheOldRowInsteadOfAddingOne(): void
    {
        $versionId = $this->seedVersionWithDates(['2026-11-04']);
        $this->sync($versionId);

        $this->sipgo()->table('events_versions_dates')
            ->where('events_versions_id', $versionId)
            ->update(['start_time' => '14:00:00', 'end_time' => '18:00:00']);
        $this->sync($versionId);

        $dates = $this->liveDates($versionId);
        $this->assertCount(1, $dates);
        $this->assertStringContainsString('14:00', (string) $dates->first()->start_time);
    }

    public function testAVersionWhoseSipgoDatesAllVanishedIsLeftAlone(): void
    {
        $versionId = $this->seedVersionWithDates(['2026-11-04', '2026-11-05']);
        $this->sync($versionId);

        $this->sipgo()->table('events_versions_dates')->where('events_versions_id', $versionId)->update(['is_deleted' => 1]);
        $this->sync($versionId);

        $this->assertSame(2, $this->liveDates($versionId)->count());
    }

    public function testTheHourlyPullDropsWhatSipgoDeletedButKeepsADateAddedInKanvas(): void
    {
        $versionId = $this->seedVersionWithDates(['2026-11-04', '2026-11-05', '2026-11-06']);
        $this->fullPull();

        EventVersionDate::create([
            'event_version_id' => $this->version($versionId)->getId(),
            'users_id' => static::$cachedUser->getId(),
            'event_date' => '2026-11-20',
            'start_time' => '09:00:00',
            'end_time' => '12:00:00',
        ]);
        $this->sipgo()->table('events_versions_dates')
            ->where('events_versions_id', $versionId)
            ->where('event_date', '2026-11-06')
            ->update(['is_deleted' => 1]);

        $this->fullPull();

        $this->assertSame(
            ['2026-11-04', '2026-11-05', '2026-11-20'],
            $this->liveDates($versionId)->map->getDate()->values()->all(),
            'the import removes its own dropped date and never one added in Kanvas'
        );
    }

    public function testAnOnDemandSyncAlsoClearsDatesImportedBeforeTheyWereMarked(): void
    {
        $versionId = $this->seedVersionWithDates(['2026-07-01', '2026-11-04']);
        $this->sync($versionId);

        // Rows imported before the marker existed carry none.
        DB::connection('ecosystem')->table('apps_custom_fields')
            ->where('model_name', EventVersionDate::class)
            ->where('name', CustomFieldEnum::INTRAS_EVENT_VERSION_DATE_ID->value)
            ->whereIn('entity_id', $this->liveDates($versionId)->modelKeys())
            ->delete();
        $this->sipgo()->table('events_versions_dates')
            ->where('events_versions_id', $versionId)
            ->where('event_date', '2026-07-01')
            ->update(['is_deleted' => 1]);

        $this->fullPull();
        $this->assertSame(2, $this->liveDates($versionId)->count(), 'the hourly pull cannot tell an unmarked row is imported');

        $this->sync($versionId);
        $this->assertSame(['2026-11-04'], $this->liveDates($versionId)->map->getDate()->values()->all());
    }

    private function fullPull(): void
    {
        new PullEventsFromIntrasAction(
            app: $this->kanvasApp,
            company: $this->company,
            user: static::$cachedUser,
            agencyId: self::AGENCY_ID,
        )->execute();
    }

    /**
     * @param list<string> $dates
     */
    private function seedVersionWithDates(array $dates): int
    {
        $versionId = random_int(9_000_000, 9_999_999);
        $this->seedSipgoVersion($versionId, []);

        $sipgo = $this->sipgo();
        $sipgo->table('events_versions_dates')->where('events_versions_id', $versionId)->delete();

        foreach ($dates as $date) {
            $sipgo->table('events_versions_dates')->insert([
                'events_versions_id' => $versionId,
                'event_date' => $date,
                'start_time' => '09:00:00',
                'end_time' => '17:00:00',
            ]);
        }

        return $versionId;
    }

    private function sync(int $versionId): void
    {
        new SyncSipgoRecordAction(
            $this->kanvasApp,
            $this->company,
            static::$cachedUser,
            SipgoReference::parse('VE' . $versionId)
        )->execute();
    }

    private function version(int $legacyId): EventVersion
    {
        /** @var EventVersion|null $version */
        $version = SipgoReference::parse('VE' . $legacyId)->resolve($this->kanvasApp, CompanyScope::ownCompanyOnly($this->kanvasApp, $this->company));
        $this->assertNotNull($version, 'VE' . $legacyId . ' was imported');

        return $version->refresh();
    }

    private function liveDates(int $legacyId)
    {
        return EventVersionDate::query()
            ->where('event_version_id', $this->version($legacyId)->getId())
            ->orderBy('event_date')
            ->get();
    }
}
