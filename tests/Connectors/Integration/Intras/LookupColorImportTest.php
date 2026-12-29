<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Intras;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Intras\Actions\PullLookupDataFromIntrasAction;
use Kanvas\Connectors\Intras\Enums\CustomFieldEnum;
use Kanvas\Event\Events\Models\EventCategory;
use Kanvas\Event\Events\Models\EventClass;
use Kanvas\Event\Participants\Models\ParticipantType;
use Kanvas\Event\Support\Setup;
use PHPUnit\Framework\Attributes\Group;
use Tests\Connectors\Integration\Intras\Concerns\UsesSipgoScratchSchema;
use Tests\TestCase;

/**
 * SIPGO's calendar paints a version with `events_categories.color`, falling back to
 * `events_classes.color`; the Kanvas calendar reads the same values from the `color` custom field.
 */
#[Group('serial')]
final class LookupColorImportTest extends TestCase
{
    use DatabaseTransactions;
    use UsesSipgoScratchSchema;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'event'];

    private const int AGENCY_ID = 1;
    private const int CLASS_ID = 31;
    private const int CATEGORY_ID = 41;

    private Apps $kanvasApp;
    private Companies $company;
    private string $suffix;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $this->company = static::$cachedUser->getCurrentCompany();
        $this->suffix = uniqid();

        $this->createSipgoSchema();
        $this->createSipgoLookupSchema();
        $this->pointIntrasAtScratchDatabase();

        new Setup($this->kanvasApp, static::$cachedUser, $this->company)->run();
    }

    protected function tearDown(): void
    {
        $this->restoreIntrasSettings();

        parent::tearDown();
    }

    public function testClassAndCategoryColorsAreImportedAsStoredInSipgo(): void
    {
        $this->pull();

        $this->assertSame('#3f6fb0', $this->eventClass()->get(CustomFieldEnum::COLOR->value));
        $this->assertSame('#e67e22', $this->eventCategory()->get(CustomFieldEnum::COLOR->value));
    }

    public function testAColorChangedInSipgoIsReflectedOnTheNextRun(): void
    {
        $this->pull();

        $this->sipgo()->table('events_classes')->where('id', self::CLASS_ID)->update(['color' => '#27ae60']);
        $this->sipgo()->table('events_categories')->where('id', self::CATEGORY_ID)->update(['color' => '#8e44ad']);
        $this->pull();

        $this->assertSame('#27ae60', $this->eventClass()->get(CustomFieldEnum::COLOR->value));
        $this->assertSame('#8e44ad', $this->eventCategory()->get(CustomFieldEnum::COLOR->value));
    }

    public function testAColorClearedInSipgoIsRemovedSoTheCategoryFallsBackToItsClass(): void
    {
        $this->pull();

        $this->sipgo()->table('events_categories')->where('id', self::CATEGORY_ID)->update(['color' => '']);
        $this->pull();

        $this->assertNull($this->eventCategory()->getCustomField(CustomFieldEnum::COLOR->value));
        $this->assertSame('#3f6fb0', $this->eventClass()->get(CustomFieldEnum::COLOR->value));
    }

    public function testOnlyTheParticipationTypesCountAsAttendance(): void
    {
        $this->sipgo()->table('inscriptions_types')->insert([
            ['id' => 1, 'name' => 'CONFIRMADO PLAN'],
            ['id' => 3, 'name' => 'INTERESADO EVENTO'],
        ]);

        $this->pull();

        $this->assertTrue($this->participantType('CONFIRMADO PLAN')->counts_as_attendance);
        $this->assertFalse($this->participantType('INTERESADO EVENTO')->counts_as_attendance);
    }

    private function participantType(string $name): ParticipantType
    {
        return ParticipantType::fromApp($this->kanvasApp)
            ->fromCompany($this->company)
            ->where('name', $name)
            ->firstOrFail();
    }

    private function pull(): void
    {
        new PullLookupDataFromIntrasAction(
            $this->kanvasApp,
            $this->company,
            static::$cachedUser,
            self::AGENCY_ID,
        )->execute();
    }

    private function eventClass(): EventClass
    {
        return EventClass::fromApp($this->kanvasApp)
            ->fromCompany($this->company)
            ->where('name', 'Abierto ' . $this->suffix)
            ->firstOrFail();
    }

    private function eventCategory(): EventCategory
    {
        return EventCategory::fromApp($this->kanvasApp)
            ->fromCompany($this->company)
            ->where('name', 'Liderazgo ' . $this->suffix)
            ->firstOrFail();
    }

    /**
     * Through `intras_fixture` (configured by createSipgoSchema): DDL on `mysql` would commit the
     * test's transaction.
     */
    private function createSipgoLookupSchema(): void
    {
        $fixture = DB::connection('intras_fixture');
        $db = self::SIPGO_DATABASE;

        foreach (['events_types', 'events_statuses', 'themes', 'themes_areas', 'inscriptions_types'] as $table) {
            $fixture->statement("DROP TABLE IF EXISTS `{$db}`.`{$table}`");
            $fixture->statement("CREATE TABLE `{$db}`.`{$table}` (
                id INT UNSIGNED NOT NULL PRIMARY KEY,
                name VARCHAR(64) NOT NULL,
                is_deleted TINYINT(1) NOT NULL DEFAULT 0
            )");
        }

        $fixture->statement("DROP TABLE IF EXISTS `{$db}`.events_classes, `{$db}`.events_categories");
        $fixture->statement("CREATE TABLE `{$db}`.events_classes (
            id INT UNSIGNED NOT NULL PRIMARY KEY,
            agencies_id INT UNSIGNED NOT NULL,
            name VARCHAR(64) NOT NULL,
            color VARCHAR(16) NULL,
            is_deleted TINYINT(1) NOT NULL DEFAULT 0
        )");
        $fixture->statement("CREATE TABLE `{$db}`.events_categories (
            id INT UNSIGNED NOT NULL PRIMARY KEY,
            agencies_id INT UNSIGNED NOT NULL,
            name VARCHAR(64) NOT NULL,
            events_types_id INT UNSIGNED NULL,
            events_classes_id INT UNSIGNED NULL,
            color VARCHAR(16) NULL,
            is_deleted TINYINT(1) NOT NULL DEFAULT 0
        )");

        $fixture->table("{$db}.events_classes")->insert([
            'id' => self::CLASS_ID,
            'agencies_id' => self::AGENCY_ID,
            'name' => 'Abierto ' . $this->suffix,
            'color' => '#3f6fb0',
        ]);
        $fixture->table("{$db}.events_categories")->insert([
            'id' => self::CATEGORY_ID,
            'agencies_id' => self::AGENCY_ID,
            'name' => 'Liderazgo ' . $this->suffix,
            'events_classes_id' => self::CLASS_ID,
            'color' => '#e67e22',
        ]);
    }
}
