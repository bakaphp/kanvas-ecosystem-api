<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\BrushCrazy;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\BrushCrazy\Actions\SeedBrushCrazyLookupDataAction;
use Kanvas\Connectors\BrushCrazy\Actions\SyncCalendarableFromBrushCrazyAction;
use Kanvas\Connectors\BrushCrazy\Enums\CalendarableTypeEnum;
use Kanvas\Connectors\BrushCrazy\Support\StudioContext;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Themes\Models\ThemeArea;
use Tests\TestCase;

/**
 * Lessons of the same painting share one Event. A cancelled lesson used to write its deleted flag
 * onto that Event, leaving the live lessons on a deleted Event and failing the public calendar with
 * `Cannot return null for non-nullable field "EventVersion.event"`.
 */
final class CalendarableGroupedEventDeletionTest extends TestCase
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

        $this->name = 'Starry Night ' . random_int(10_000_000, 99_999_999);
    }

    public function testACancelledLessonLeavesTheEventItsLiveSiblingUses(): void
    {
        $live = $this->sync->fromRow(CalendarableTypeEnum::LESSON, $this->lesson(random_int(10_000_000, 49_999_999)));
        $cancelledId = random_int(50_000_000, 99_999_999);
        $cancelled = $this->sync->fromRow(CalendarableTypeEnum::LESSON, $this->lesson($cancelledId));
        $this->assertSame($live->event_id, $cancelled->event_id, 'lessons of one painting share an Event');

        $this->sync->fromRow(CalendarableTypeEnum::LESSON, $this->lesson($cancelledId, deleted: true));

        $this->assertNotNull($live->fresh()->event, 'the live lesson must keep its Event');
    }

    public function testTheLastLessonCancelledDeletesTheEvent(): void
    {
        $id = random_int(10_000_000, 99_999_999);
        $version = $this->sync->fromRow(CalendarableTypeEnum::LESSON, $this->lesson($id));

        $this->sync->fromRow(CalendarableTypeEnum::LESSON, $this->lesson($id, deleted: true));

        $this->assertTrue((bool) Event::withTrashed()->findOrFail($version->event_id)->is_deleted);
    }

    private function lesson(int $id, bool $deleted = false): object
    {
        return (object) [
            'id' => $id,
            'studio_id' => 2,
            'name' => $this->name,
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
            'deleted_at' => $deleted ? '2025-02-15 00:00:00' : null,
        ];
    }
}
