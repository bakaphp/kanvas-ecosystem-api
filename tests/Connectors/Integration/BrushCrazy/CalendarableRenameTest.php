<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\BrushCrazy;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\BrushCrazy\Actions\SeedBrushCrazyLookupDataAction;
use Kanvas\Connectors\BrushCrazy\Actions\SyncCalendarableFromBrushCrazyAction;
use Kanvas\Connectors\BrushCrazy\Enums\CalendarableTypeEnum;
use Kanvas\Connectors\BrushCrazy\Support\StudioContext;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Events\Models\EventVersion;
use Kanvas\Event\Themes\Models\ThemeArea;
use Tests\TestCase;

/**
 * A class without a painting is grouped into an Event by its name, so renaming it at the source
 * points it at another Event. The site links the version, which must follow the class there.
 */
final class CalendarableRenameTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'event', 'ecosystem'];

    private SyncCalendarableFromBrushCrazyAction $sync;

    private string $name;

    protected function setUp(): void
    {
        parent::setUp();

        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        new SeedBrushCrazyLookupDataAction($app, $company, $user)->execute();

        $this->sync = new SyncCalendarableFromBrushCrazyAction(
            $app,
            $user,
            new StudioContext(
                bcStudioId: 2,
                company: $company,
                branch: $company->defaultBranch,
                themeArea: ThemeArea::where('companies_id', $company->getId())
                    ->where('apps_id', $app->getId())
                    ->where('name', SeedBrushCrazyLookupDataAction::UNASSIGNED)
                    ->firstOrFail(),
                timezone: 'America/Denver',
            ),
            Carbon::now('UTC'),
        );

        $this->name = 'Candle Workshop ' . random_int(10_000_000, 99_999_999);
    }

    public function testARenamedClassKeepsItsVersionUnderTheNewName(): void
    {
        $id = random_int(10_000_000, 99_999_999);
        $before = $this->sync->fromRow(CalendarableTypeEnum::WORKSHOP, $this->workshop($id, $this->name));

        $after = $this->sync->fromRow(
            CalendarableTypeEnum::WORKSHOP,
            $this->workshop($id, 'Making ' . $this->name)
        );

        $this->assertSame($before->getId(), $after->getId(), 'the site links this version');
        $this->assertSame('Making ' . $this->name, $after->fresh()->name);
        $this->assertNotSame($before->event_id, $after->fresh()->event_id);
        $this->assertSame(1, $this->liveVersionsOf($after));
        $this->assertTrue((bool) Event::withTrashed()->findOrFail($before->event_id)->is_deleted);
    }

    public function testARenamedClassLeavesTheOldEventToItsSiblings(): void
    {
        $sibling = $this->sync->fromRow(
            CalendarableTypeEnum::WORKSHOP,
            $this->workshop(random_int(10_000_000, 49_999_999), $this->name)
        );
        $id = random_int(50_000_000, 99_999_999);
        $this->sync->fromRow(CalendarableTypeEnum::WORKSHOP, $this->workshop($id, $this->name));

        $this->sync->fromRow(CalendarableTypeEnum::WORKSHOP, $this->workshop($id, 'Making ' . $this->name));

        $this->assertFalse((bool) Event::withTrashed()->findOrFail($sibling->event_id)->is_deleted);
    }

    /** The row an earlier rename created under the new Event is kept; the stale one is retired. */
    public function testADuplicateLeftByAnEarlierRenameIsRetired(): void
    {
        $id = random_int(10_000_000, 49_999_999);
        $stale = $this->sync->fromRow(CalendarableTypeEnum::WORKSHOP, $this->workshop($id, $this->name));
        $renamedEvent = $this->sync->fromRow(
            CalendarableTypeEnum::WORKSHOP,
            $this->workshop(random_int(50_000_000, 99_999_999), 'Making ' . $this->name)
        )->event_id;
        $duplicate = $stale->replicate();
        $duplicate->event_id = $renamedEvent;
        $duplicate->uuid = Str::uuid()->toString();
        $duplicate->saveQuietly();

        $kept = $this->sync->fromRow(
            CalendarableTypeEnum::WORKSHOP,
            $this->workshop($id, 'Making ' . $this->name)
        );

        $this->assertSame($duplicate->getId(), $kept->getId());
        $this->assertSame(1, $this->liveVersionsOf($kept));
        $this->assertTrue((bool) $stale->fresh()->is_deleted);
        $this->assertNotSame($kept->slug, $stale->fresh()->slug);
        $this->assertTrue((bool) Event::withTrashed()->findOrFail($stale->event_id)->is_deleted);
    }

    private function liveVersionsOf(EventVersion $version): int
    {
        return EventVersion::withTrashed()
            ->where('companies_id', $version->companies_id)
            ->where('slug', $version->slug)
            ->where('version', $version->version)
            ->where('is_deleted', 0)
            ->count();
    }

    private function workshop(int $id, string $name): object
    {
        return (object) [
            'id' => $id,
            'studio_id' => 2,
            'name' => $name,
            'description' => null,
            'type' => null,
            'start' => '2025-03-01 01:00:00',
            'end' => '2025-03-01 03:00:00',
            'occupancy' => 20,
            'painting_id' => null,
            'assignee_id' => null,
            'published_at' => '2025-02-01 00:00:00',
            'rsvp' => 0,
            'private' => 0,
            'fundraiser' => 0,
            'password' => null,
            'deleted_at' => null,
        ];
    }
}
