<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Intras;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\CompanyScope;
use Kanvas\Connectors\Intras\Actions\BackfillParticipantPhotosFromIntrasAction;
use Kanvas\Connectors\Intras\Actions\PullParticipantsFromIntrasAction;
use Kanvas\Connectors\Intras\Actions\SyncSipgoRecordAction;
use Kanvas\Connectors\Intras\Enums\CustomFieldEnum;
use Kanvas\Connectors\Intras\Support\SipgoReference;
use Kanvas\Guild\Customers\Models\People;
use PHPUnit\Framework\Attributes\Group;
use Tests\Connectors\Integration\Intras\Concerns\SeedsSipgoEventGraph;
use Tests\TestCase;

#[Group('serial')]
final class ParticipantPhotoImportTest extends TestCase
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

    public function testThePullLinksTheNewestLivePhoto(): void
    {
        $participantId = $this->seedParticipant();
        $this->addSipgoFile($participantId, 5, 'https://sipgo-test.s3.amazonaws.com/old.jpg');
        $this->addSipgoFile($participantId, 6, 'https://sipgo-test.s3.amazonaws.com/current.jpg');
        $this->addSipgoFile($participantId, 6, 'https://sipgo-test.s3.amazonaws.com/deleted.jpg', isDeleted: true);
        $this->addSipgoFile($participantId, 2, 'https://sipgo-test.s3.amazonaws.com/a-document.pdf');

        $this->sync('PA' . $participantId);

        $this->assertSame('https://sipgo-test.s3.amazonaws.com/current.jpg', $this->photoUrl($this->person($participantId)));
    }

    public function testANewerSipgoPhotoReplacesTheLinkedOneAndARepeatChangesNothing(): void
    {
        $participantId = $this->seedParticipant();
        $this->addSipgoFile($participantId, 5, 'https://sipgo-test.s3.amazonaws.com/first.jpg');
        $this->sync('PA' . $participantId);

        $this->addSipgoFile($participantId, 5, 'https://sipgo-test.s3.amazonaws.com/second.jpg');
        $this->sync('PA' . $participantId);
        $this->sync('PA' . $participantId);

        $person = $this->person($participantId);
        $this->assertSame('https://sipgo-test.s3.amazonaws.com/second.jpg', $this->photoUrl($person));
        $this->assertSame(1, $person->files()->where('filesystem_entities.field_name', 'photo')->count());
    }

    public function testAPhotoSetInKanvasIsNeverReplaced(): void
    {
        $participantId = $this->seedParticipant();
        $this->sync('PA' . $participantId);

        $person = $this->person($participantId);
        $person->addFileFromUrl('https://cdn.example.com/uploaded-in-kanvas.jpg', 'photo', $this->kanvasApp);

        $this->addSipgoFile($participantId, 5, 'https://sipgo-test.s3.amazonaws.com/legacy.jpg');
        $this->sync('PA' . $participantId);

        $this->assertSame('https://cdn.example.com/uploaded-in-kanvas.jpg', $this->photoUrl($this->person($participantId)));
    }

    public function testAnIncrementalPullPicksUpAPhotoUploadedSinceTheLastRun(): void
    {
        $participantId = $this->seedParticipant();
        $this->sync('PA' . $participantId);

        $this->sipgo()->table('participants')->where('id', $participantId)->update(['updated_at' => Carbon::now()->subDays(3)]);
        $this->addSipgoFile($participantId, 5, 'https://sipgo-test.s3.amazonaws.com/new-upload.jpg');

        new PullParticipantsFromIntrasAction(
            app: $this->kanvasApp,
            company: $this->company,
            user: static::$cachedUser,
            lastSyncAt: Carbon::now()->subHour()->toDateTimeString(),
            agencyId: self::AGENCY_ID,
        )->execute();

        $this->assertSame('https://sipgo-test.s3.amazonaws.com/new-upload.jpg', $this->photoUrl($this->person($participantId)));
    }

    public function testTheBackfillLinksPhotosOfPeopleAlreadyImported(): void
    {
        $participantId = $this->seedParticipant();
        $this->sync('PA' . $participantId);
        $this->addSipgoFile($participantId, 6, 'https://sipgo-test.s3.amazonaws.com/backfilled.jpg');

        $dryRun = new BackfillParticipantPhotosFromIntrasAction($this->kanvasApp, $this->company, dryRun: true)->execute();
        $this->assertSame(0, $dryRun['linked']);
        $this->assertNull($this->photoUrl($this->person($participantId)), 'a dry run links nothing');

        $result = new BackfillParticipantPhotosFromIntrasAction($this->kanvasApp, $this->company)->execute();

        $this->assertGreaterThanOrEqual(1, $result['with_photo']);
        $this->assertSame(1, $result['linked']);
        $this->assertSame('https://sipgo-test.s3.amazonaws.com/backfilled.jpg', $this->photoUrl($this->person($participantId)));
    }

    public function testAPhotoKeyWithSpacesOrAccentsIsLinkedEncoded(): void
    {
        $participantId = $this->seedParticipant();
        $this->addSipgoFile($participantId, 5, 'https://sipgo-test.s3.amazonaws.com/production/participants/foto josé%20ya.jpg');

        $this->sync('PA' . $participantId);

        $this->assertSame(
            'https://sipgo-test.s3.amazonaws.com/production/participants/foto%20jos%C3%A9%20ya.jpg',
            $this->photoUrl($this->person($participantId))
        );
    }

    private function seedParticipant(): int
    {
        $participantId = random_int(9_000_000, 9_999_999);
        $this->seedSipgoVersion(random_int(9_000_000, 9_999_999), [
            $participantId => ['first' => 'Lucia', 'last' => 'Brito', 'position' => 'Gerente'],
        ]);

        return $participantId;
    }

    private function addSipgoFile(
        int $participantId,
        int $subject,
        string $url,
        bool $isDeleted = false
    ): void {
        $this->sipgo()->table('files')->insert([
            'participants_id' => $participantId,
            'files_subjects_id' => $subject,
            'file_url' => $url,
            'is_deleted' => $isDeleted ? 1 : 0,
            'created_at' => Carbon::now()->toDateTimeString(),
        ]);
    }

    private function sync(string $reference): void
    {
        new SyncSipgoRecordAction(
            $this->kanvasApp,
            $this->company,
            static::$cachedUser,
            SipgoReference::parse($reference)
        )->execute();
    }

    private function person(int $legacyId): People
    {
        /** @var People|null $people */
        $people = SipgoReference::parse('PA' . $legacyId)->resolve($this->kanvasApp, CompanyScope::ownCompanyOnly($this->kanvasApp, $this->company));
        $this->assertNotNull($people, 'PA' . $legacyId . ' was imported');

        return $people->refresh();
    }

    private function photoUrl(People $people): ?string
    {
        return $people->getFileByName('photo')?->filesystem?->url;
    }
}
