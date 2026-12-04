<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Intras;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\CompanyScope;
use Kanvas\Connectors\Intras\Actions\SyncSipgoRecordAction;
use Kanvas\Connectors\Intras\Enums\CustomFieldEnum;
use Kanvas\Connectors\Intras\Support\SipgoReference;
use Kanvas\Event\Events\Models\EventVersionParticipant;
use Kanvas\Event\Participants\Models\Participant;
use Kanvas\Guild\Customers\Actions\MergePeopleAction;
use Kanvas\Guild\Customers\Models\People;
use PHPUnit\Framework\Attributes\Group;
use Tests\Connectors\Integration\Intras\Concerns\SeedsSipgoEventGraph;
use Tests\TestCase;

/**
 * After two SIPGO participants are merged in Kanvas, both keep their legacy id in SIPGO until the
 * SIPGO side is merged too. The hourly pull must not undo the Kanvas merge in that window.
 */
#[Group('serial')]
final class MergedParticipantSyncTest extends TestCase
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

    public function testAResyncKeepsTheMergedRegistrationsOnTheSurvivorAndLeavesItsProfileAlone(): void
    {
        $oldEdition = random_int(9_000_000, 9_499_999);
        $newEdition = random_int(9_500_000, 9_999_999);
        $old = random_int(8_000_000, 8_499_999);
        $current = random_int(8_500_000, 8_999_999);

        $this->seedSipgoVersion($oldEdition, [$old => ['first' => 'Marta', 'last' => 'Ozuna', 'position' => 'Analista']]);
        $this->seedSipgoVersion($newEdition, [$current => ['first' => 'Marta', 'last' => 'Ozuna', 'position' => 'Gerente de Mercadeo']]);
        $this->sync('VE' . $oldEdition);
        $this->sync('VE' . $newEdition);

        $discarded = $this->person($old);
        $survivor = $this->person($current);

        new MergePeopleAction(source: $discarded, target: $survivor, user: static::$cachedUser)->execute();
        $this->assertSame(2, $this->registrationsOf($survivor), 'the merge moves both registrations');

        // SIPGO still holds the secondary, archived by the SIPGO-side merge, with its old data.
        $this->sipgo()->table('participants')->where('id', $old)->update(['is_deleted' => 1, 'first_name' => 'Martina']);
        $this->sync('VE' . $oldEdition);
        $this->sync('PA' . $old);

        $survivor = People::query()->findOrFail($survivor->getId());
        $this->assertFalse((bool) $survivor->is_deleted, 'archiving the secondary in SIPGO must not delete the survivor');
        $this->assertSame('Marta', $survivor->firstname, 'the secondary\'s SIPGO profile must not overwrite the survivor');
        $this->assertSame('Gerente de Mercadeo', $survivor->get('position'));
        $this->assertSame(2, $this->registrationsOf($survivor), 'a resync must not move the registrations back');
    }

    private function registrationsOf(People $people): int
    {
        $participantIds = Participant::query()->where('people_id', $people->getId())->pluck('id');

        return EventVersionParticipant::query()->whereIn('participant_id', $participantIds)->count();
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
}
