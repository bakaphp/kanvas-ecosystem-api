<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\SalesAssists;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Internal\Handlers\InternalHandler;
use Kanvas\Connectors\SalesAssist\Actions\AssignDealerTagToLeadAction;
use Kanvas\Connectors\SalesAssist\Activities\AssignDealerTagToLeadActivity;
use Kanvas\Connectors\SalesAssist\Enums\ConfigurationEnum;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Models\StoredWorkflow;
use Tests\Connectors\Traits\HasIntegrationCompany;
use Tests\TestCase;

/**
 * A fresh company per test: the rooftop map is a company setting, which lands in Redis and never
 * rolls back, so setting it on the shared test company would leak into every other test.
 */
class AssignDealerTagToLeadActionTest extends TestCase
{
    use DatabaseTransactions;
    use HasIntegrationCompany;

    protected $connectionsToTransact = [null, 'crm', 'social'];

    protected function setUp(): void
    {
        parent::setUp();

        SystemModules::firstOrCreate(
            ['model_name' => Lead::class],
            ['name' => 'Leads', 'slug' => 'leads', 'description' => 'Leads system module']
        );
    }

    public function testTheFirstAssignmentLeavesASystemNote(): void
    {
        $lead = $this->createLead(stockNumber: 'S4410');

        new AssignDealerTagToLeadAction($lead)->execute();

        $this->assertSame(['Lot Assigned: Store South'], $this->lotNotes($lead));
    }

    public function testAMoveToAnotherRooftopLeavesASystemNote(): void
    {
        $lead = $this->createLead(stockNumber: 'S4410');
        new AssignDealerTagToLeadAction($lead)->execute();

        $lead->leads_owner_id = $this->createOwner('Store North');
        $lead->saveQuietly();
        new AssignDealerTagToLeadAction($lead->refresh())->execute();

        $this->assertSame(
            ['Lot Assigned: Store South', 'Lot Changed: Store South → Store North'],
            $this->lotNotes($lead)
        );
    }

    public function testANewVehicleInTheSameRooftopLeavesNoSecondNote(): void
    {
        $lead = $this->createLead(stockNumber: 'S4410');
        new AssignDealerTagToLeadAction($lead)->execute();

        $lead->set(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value, ['stockNumber' => 'S9001']);
        $result = new AssignDealerTagToLeadAction($lead->refresh())->execute();

        $this->assertSame('Store South', $result['tag']);
        $this->assertSame(['Lot Assigned: Store South'], $this->lotNotes($lead));
    }

    public function testARunCutShortBeforeTheTriggerStillAnnouncesTheRooftop(): void
    {
        $lead = $this->createLead(stockNumber: 'S4410');
        $lead->addTag('Store South');

        new AssignDealerTagToLeadAction($lead)->execute();
        new AssignDealerTagToLeadAction($lead->refresh())->execute();

        $this->assertSame(['Lot Assigned: Store South'], $this->lotNotes($lead));
    }

    public function testALeadTaggedBeforeTheNoteExistedIsNotAnnouncedAgain(): void
    {
        $lead = $this->createLead(stockNumber: 'S4410');
        $lead->addTag('Store South');
        $lead->set(LeadCustomFieldEnum::DEALER_TAG_TRIGGER->value, AssignDealerTagToLeadAction::TRIGGER_VEHICLE);

        new AssignDealerTagToLeadAction($lead)->execute();
        $this->assertSame([], $this->lotNotes($lead));

        $lead->leads_owner_id = $this->createOwner('Store North');
        $lead->saveQuietly();
        new AssignDealerTagToLeadAction($lead->refresh())->execute();

        $this->assertSame(['Lot Changed: Store South → Store North'], $this->lotNotes($lead));
    }

    public function testAnOwnerInTheSameRooftopLeavesNoSecondNote(): void
    {
        $lead = $this->createLead(stockNumber: 'S4410');
        new AssignDealerTagToLeadAction($lead)->execute();

        $lead->leads_owner_id = $this->createOwner('store south');
        $lead->saveQuietly();
        $result = new AssignDealerTagToLeadAction($lead->refresh())->execute();

        $this->assertSame(AssignDealerTagToLeadAction::TRIGGER_OWNER, $result['trigger']);
        $this->assertSame(['Lot Assigned: Store South'], $this->lotNotes($lead));
    }

    public function testALotAPersonChoseIsKeptAgainstTheRules(): void
    {
        $lead = $this->createLead(stockNumber: 'S4410');
        new AssignDealerTagToLeadAction($lead)->execute();

        $assigned = new AssignDealerTagToLeadAction($lead->refresh())->assignManually(' store north ');

        $this->assertSame(['tag' => 'Store North', 'previous' => 'Store South'], $assigned);

        $lead->leads_owner_id = $this->createOwner('Store South');
        $lead->saveQuietly();
        $lead->set(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value, ['stockNumber' => 'S9001']);
        $result = new AssignDealerTagToLeadAction($lead->refresh())->execute();

        $this->assertTrue($result['skipped']);
        $this->assertSame(AssignDealerTagToLeadAction::TRIGGER_MANUAL, $result['trigger']);
        $this->assertSame(['Store North'], $this->tagNames($lead));
        $this->assertSame(
            ['Lot Assigned: Store South', 'Lot Changed: Store South → Store North'],
            $this->lotNotes($lead)
        );
    }

    public function testAPersonCanOverruleAnOwnerAssignedLot(): void
    {
        $lead = $this->createLead(stockNumber: 'N1002', ownerId: $this->createOwner('Store North'));
        new AssignDealerTagToLeadAction($lead)->execute();

        new AssignDealerTagToLeadAction($lead->refresh())->assignManually('Store South');

        $this->assertSame(['Store South'], $this->tagNames($lead));
    }

    public function testALeadWithTwoRooftopTagsReadsTheFirstConfiguredOne(): void
    {
        $lead = $this->createLead(stockNumber: 'X1');
        $lead->addTags(['Store South', 'Store North']);

        $this->assertSame('Store North', AssignDealerTagToLeadAction::lotOf($lead));
    }

    public function testALotTheCompanyDoesNotHaveIsRefused(): void
    {
        $lead = $this->createLead(stockNumber: 'S4410');
        new AssignDealerTagToLeadAction($lead)->execute();

        $this->assertNull(new AssignDealerTagToLeadAction($lead->refresh())->assignManually('Store West'));
        $this->assertSame(['Store South'], $this->tagNames($lead));
    }

    public function testALeadThatMatchesNoRooftopLeavesNoNote(): void
    {
        $lead = $this->createLead(stockNumber: 'X1');

        new AssignDealerTagToLeadAction($lead)->execute();

        $this->assertSame([], $this->lotNotes($lead));
    }

    public function testVehicleStockNumberTagsALeadWithNoOwner(): void
    {
        $lead = $this->createLead(stockNumber: 's-4410');

        $result = new AssignDealerTagToLeadAction($lead)->execute();

        $this->assertSame('Store South', $result['tag']);
        $this->assertSame(AssignDealerTagToLeadAction::TRIGGER_VEHICLE, $result['trigger']);
        $this->assertSame(['Store South'], $this->tagNames($lead));
    }

    public function testOwnerTeamWinsOverTheVehicle(): void
    {
        $lead = $this->createLead(stockNumber: 'S4410', ownerId: $this->createOwner('Store North'));

        $result = new AssignDealerTagToLeadAction($lead)->execute();

        $this->assertSame('Store North', $result['tag']);
        $this->assertSame(AssignDealerTagToLeadAction::TRIGGER_OWNER, $result['trigger']);
        $this->assertSame(['Store North'], $this->tagNames($lead));
    }

    public function testAnOwnerAssignedLaterReplacesTheVehicleTag(): void
    {
        $lead = $this->createLead(stockNumber: 'S4410');
        $lead->addTag('vip');
        new AssignDealerTagToLeadAction($lead)->execute();

        $lead->leads_owner_id = $this->createOwner('store north');
        $lead->saveQuietly();
        new AssignDealerTagToLeadAction($lead->refresh())->execute();

        $this->assertSame(['Store North', 'vip'], $this->tagNames($lead));
    }

    public function testRunningAgainDoesNotDuplicateTheTag(): void
    {
        $lead = $this->createLead(stockNumber: 'N1002', ownerId: $this->createOwner('Store North'));

        new AssignDealerTagToLeadAction($lead)->execute();
        new AssignDealerTagToLeadAction($lead->refresh())->execute();

        $this->assertSame(['Store North'], $this->tagNames($lead));
    }

    public function testAnOwnerAssignedTagIsFinal(): void
    {
        $lead = $this->createLead(stockNumber: 'N1002', ownerId: $this->createOwner('Store North'));
        new AssignDealerTagToLeadAction($lead)->execute();

        $lead->leads_owner_id = $this->createOwner('Store South');
        $lead->saveQuietly();
        $result = new AssignDealerTagToLeadAction($lead->refresh())->execute();

        $this->assertTrue($result['skipped']);
        $this->assertSame(['Store North'], $this->tagNames($lead));
    }

    public function testAnOwnersNewDealerTagAppliesOnlyOnReassignment(): void
    {
        $owner = Users::factory()->create();
        $lead = $this->createLead(stockNumber: 'S4410', ownerId: $owner->getId());
        new AssignDealerTagToLeadAction($lead)->execute();

        $owner->set(ConfigurationEnum::USER_DEALER_TAG->value, 'Store North');
        $sameOwner = new AssignDealerTagToLeadAction($lead->refresh())->execute();

        $this->assertTrue($sameOwner['skipped']);
        $this->assertSame(['Store South'], $this->tagNames($lead));

        $lead->leads_owner_id = $this->createOwner('Store North');
        $lead->saveQuietly();
        $newOwner = new AssignDealerTagToLeadAction($lead->refresh())->execute();

        $this->assertSame('Store North', $newOwner['tag']);
        $this->assertSame(['Store North'], $this->tagNames($lead));
    }

    public function testAnOwnerChangeWithNoMatchIsRecordedSoTheNextRunSkips(): void
    {
        $lead = $this->createLead(stockNumber: 'S4410');
        new AssignDealerTagToLeadAction($lead)->execute();

        $lead->leads_owner_id = $this->createOwner('Some Other Store');
        $lead->saveQuietly();

        $this->assertTrue(new AssignDealerTagToLeadAction($lead->refresh())->execute()['skipped']);
        $this->assertSame(
            $lead->leads_owner_id,
            (int) $lead->get(LeadCustomFieldEnum::DEALER_TAG_OWNER_ID->value)
        );
    }

    public function testANewVehicleReTagsAVehicleTaggedLead(): void
    {
        $lead = $this->createLead(stockNumber: 'N1002');
        new AssignDealerTagToLeadAction($lead)->execute();

        $lead->set(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value, ['stockNumber' => 'S4410']);
        $result = new AssignDealerTagToLeadAction($lead)->execute();

        $this->assertSame('Store South', $result['tag']);
        $this->assertSame(['Store South'], $this->tagNames($lead));
    }

    public function testTheSameVehicleSkipsWithoutLookingAgain(): void
    {
        $lead = $this->createLead(stockNumber: 'N1002');
        new AssignDealerTagToLeadAction($lead)->execute();

        $lead->set(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value, [
            'year' => 2026,
            'stockNumber' => ' n1002 ',
        ]);

        $this->assertTrue(new AssignDealerTagToLeadAction($lead)->execute()['skipped']);
    }

    public function testANewVehicleWithNoMatchKeepsTheTagAndIsRecorded(): void
    {
        $lead = $this->createLead(stockNumber: 'N1002');
        new AssignDealerTagToLeadAction($lead)->execute();

        $lead->set(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value, ['stockNumber' => 'X999']);
        new AssignDealerTagToLeadAction($lead)->execute();

        $this->assertSame(['Store North'], $this->tagNames($lead));
        $this->assertSame('X999', $lead->get(LeadCustomFieldEnum::DEALER_TAG_STOCK_NUMBER->value));
    }

    public function testANewVehicleDoesNotOverrideAnOwnerTag(): void
    {
        $lead = $this->createLead(stockNumber: 'N1002', ownerId: $this->createOwner('Store North'));
        new AssignDealerTagToLeadAction($lead)->execute();

        $lead->set(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value, ['stockNumber' => 'S4410']);

        $this->assertTrue(new AssignDealerTagToLeadAction($lead)->execute()['skipped']);
        $this->assertSame(['Store North'], $this->tagNames($lead));
    }

    public function testAnOwnerOutsideEveryTeamFallsBackToTheVehicle(): void
    {
        $lead = $this->createLead(stockNumber: 'N1002', ownerId: $this->createOwner('Some Other Store'));

        $result = new AssignDealerTagToLeadAction($lead)->execute();

        $this->assertSame('Store North', $result['tag']);
        $this->assertSame(AssignDealerTagToLeadAction::TRIGGER_VEHICLE, $result['trigger']);
    }

    public function testAnOwnerCoveringSeveralRooftopsGetsTheFirstConfiguredOne(): void
    {
        $lead = $this->createLead(
            stockNumber: 'N1002',
            ownerId: $this->createOwner(['Store South', 'Store North'])
        );

        $result = new AssignDealerTagToLeadAction($lead)->execute();

        $this->assertSame('Store North', $result['tag']);
        $this->assertSame(AssignDealerTagToLeadAction::TRIGGER_OWNER, $result['trigger']);
    }

    public function testAnOwnerWithoutTheSettingFallsBackToTheVehicle(): void
    {
        $lead = $this->createLead(stockNumber: 'S4410', ownerId: Users::factory()->create()->getId());

        $this->assertSame('Store South', new AssignDealerTagToLeadAction($lead)->execute()['tag']);
    }

    /**
     * `strtolower` leaves accented capitals alone, so "TIENDA SIMÓN" never matched "Tienda Simón".
     */
    public function testAnAccentedOwnerTagMatchesRegardlessOfCase(): void
    {
        $company = Companies::factory()->create();
        $company->set(ConfigurationEnum::LEAD_DEALER_TAGS->value, [
            ['tag' => 'Tienda Simón', 'stock_prefixes' => ['U']],
        ]);
        $lead = $this->createLead(
            stockNumber: 'X999',
            ownerId: $this->createOwner('TIENDA SIMÓN'),
            configure: false,
            company: $company
        );

        $result = new AssignDealerTagToLeadAction($lead)->execute();

        $this->assertSame('Tienda Simón', $result['tag']);
        $this->assertSame(AssignDealerTagToLeadAction::TRIGGER_OWNER, $result['trigger']);
    }

    public function testAZeroStockPrefixIsKept(): void
    {
        $company = Companies::factory()->create();
        $company->set(ConfigurationEnum::LEAD_DEALER_TAGS->value, [
            ['tag' => 'Store Zero', 'stock_prefixes' => ['0']],
        ]);
        $lead = $this->createLead(stockNumber: '0451', configure: false, company: $company);

        $this->assertSame('Store Zero', new AssignDealerTagToLeadAction($lead)->execute()['tag']);
    }

    public function testNothingMatchedLeavesTagsUntouched(): void
    {
        $lead = $this->createLead(stockNumber: 'X999');
        $lead->addTag('Store South');

        $result = new AssignDealerTagToLeadAction($lead)->execute();

        $this->assertNull($result['tag']);
        $this->assertSame(['Store South'], $this->tagNames($lead));
    }

    public function testACompanyWithoutTheMapIsANoOp(): void
    {
        $lead = $this->createLead(stockNumber: 'N1002', configure: false);

        $this->assertNull(new AssignDealerTagToLeadAction($lead)->execute()['tag']);
        $this->assertSame([], $this->tagNames($lead));
    }

    public function testActivityTagsTheLead(): void
    {
        $company = Companies::factory()->create();
        $this->setIntegration(
            app(Apps::class),
            IntegrationsEnum::INTERNAL,
            InternalHandler::class,
            $company,
            auth()->user()
        );
        $lead = $this->createLead(stockNumber: 'N1002', company: $company);

        $result = new AssignDealerTagToLeadActivity(
            0,
            now()->toDateTimeString(),
            new StoredWorkflow(),
            []
        )->execute($lead, app(Apps::class), []);

        $this->assertSame('Store North', $result['tag'] ?? null, json_encode($result));
        $this->assertSame(['Store North'], $this->tagNames($lead));
    }

    private function createLead(
        string $stockNumber,
        ?int $ownerId = null,
        bool $configure = true,
        ?Companies $company = null
    ): Lead {
        $user = auth()->user();
        $app = app(Apps::class);
        $company ??= Companies::factory()->create();

        if ($configure) {
            $company->set(ConfigurationEnum::LEAD_DEALER_TAGS->value, [
                ['tag' => 'Store North', 'stock_prefixes' => ['N']],
                ['tag' => 'Store South', 'stock_prefixes' => ['S']],
            ]);
        }

        $people = People::factory()
            ->withUserId($user->getId())
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create();

        $lead = Lead::factory()
            ->withUserId($user->getId())
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->withPeopleId($people->getId())
            ->create();

        $lead->leads_owner_id = $ownerId ?? 0;
        $lead->saveQuietly();
        $lead->set(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value, [
            'year' => 2025,
            'make' => 'Honda',
            'stockNumber' => $stockNumber,
        ]);

        return $lead;
    }

    /**
     * A fresh user each time: user settings live in Redis and are not rolled back.
     */
    private function createOwner(string|array $dealerTag): int
    {
        $owner = Users::factory()->create();
        $owner->set(ConfigurationEnum::USER_DEALER_TAG->value, $dealerTag);

        return $owner->getId();
    }

    /**
     * @return list<string>
     */
    private function lotNotes(Lead $lead): array
    {
        return Channel::where('entity_namespace', Lead::class)
            ->where('entity_id', $lead->getId())
            ->get()
            ->flatMap(fn (Channel $channel) => $channel->messages()->get())
            ->filter(fn (Message $note): bool => $note->hasTag([LeadMessageTypeEnum::AI_CONTROL->value]))
            ->sortBy('id')
            ->map(fn (Message $note): string => $note->message['content'])
            ->values()
            ->all();
    }

    private function tagNames(Lead $lead): array
    {
        return $lead->tags()->pluck('name')->sort()->values()->all();
    }
}
