<?php

declare(strict_types=1);

namespace Tests\Intelligence\Tools;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Factories\PeopleFactory;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\ListRecentActivityTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\ListStaleLeadsTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SearchDealsTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SearchLeadsTool;
use Kanvas\Companies\Support\CompanyScope;
use Kanvas\Social\Messages\Models\AppModuleMessage;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

/**
 * The case that started it: a rep left notes on a lead all day, the lead row itself was last edited
 * days ago, and "what moved today" came back empty.
 */
final class ListRecentActivityToolTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'crm', 'social'];

    /**
     * Noon in the company's timezone, so a fixture stamped "now" and a query for "today" can't
     * straddle midnight.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $timezone = $this->company()->getTimezone() ?? (string) config('app.timezone');
        Carbon::setTestNow(Carbon::now($timezone)->setTime(12, 0));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testANoteOnlyLeadIsListedAsMovedToday(): void
    {
        $noted = $this->lead(editedDaysAgo: 3, notedToday: true);
        $idle = $this->lead(editedDaysAgo: 3, notedToday: false);

        $result = $this->tool()->__invoke(since: 'today', types: ['lead'], limit: 100);

        $byId = array_column($result['lead']['records'], null, 'lead_id');
        $this->assertArrayHasKey($noted->getId(), $byId);
        $this->assertArrayNotHasKey($idle->getId(), $byId);
        $this->assertSame(['note_or_message'], $byId[$noted->getId()]['moved_by']);
        $this->assertArrayHasKey('admin_url', $byId[$noted->getId()]);
    }

    public function testCoversDealsPeopleAndOrganizationsAndOwnerOnlyNarrowsLeadsAndDeals(): void
    {
        $deal = Deal::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($this->company()->getId())
            ->create();
        $person = PeopleFactory::new()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($this->company()->getId())
            ->withUserId($this->user()->getId())
            ->create();
        $organization = Organization::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company()->getId(),
            'users_id' => $this->user()->getId(),
            'name' => 'Moved Corp ' . uniqid(),
            'address' => '',
            'total_employees' => 0,
        ]);

        foreach ([$deal, $person, $organization] as $record) {
            $this->editedAt($record, Carbon::now()->subDays(5));
            $this->stamp($record, Carbon::now());
        }

        $result = $this->tool()->__invoke(since: 'today', owner: 'nobody-' . uniqid(), limit: 100);

        $this->assertNotContains($deal->getId(), array_column($result['deal']['records'], 'deal_id'));
        $this->assertContains($person->getId(), array_column($result['person']['records'], 'person_id'));
        $this->assertContains(
            $organization->getId(),
            array_column($result['organization']['records'], 'organization_id'),
        );

        $everyone = $this->tool()->__invoke(since: 'today', types: ['deal'], limit: 100);
        $this->assertContains($deal->getId(), array_column($everyone['deal']['records'], 'deal_id'));
        $this->assertArrayNotHasKey('person', $everyone);
    }

    public function testAPastDayStillListsALeadNotedThatDayAndAgainSince(): void
    {
        $lead = $this->lead(editedDaysAgo: 5, notedToday: false);
        $today = Carbon::now();

        Carbon::setTestNow($today->copy()->subDay());
        $this->assertNotNull(new RecordLeadNoteAction($lead)->execute('Yesterday\'s call.', 'note', $this->user()));

        Carbon::setTestNow($today);
        $this->assertNotNull(new RecordLeadNoteAction($lead)->execute('Today\'s follow-up.', 'note', $this->user()));
        $this->editedAt($lead, $today->copy()->subDays(5));

        $result = $this->tool()->__invoke(since: 'yesterday', types: ['lead'], limit: 100);

        $byId = array_column($result['lead']['records'], null, 'lead_id');
        $this->assertArrayHasKey($lead->getId(), $byId, 'Today\'s note replaced the stamp; the history still has yesterday\'s');
        $this->assertSame(['note_or_message'], $byId[$lead->getId()]['moved_by']);
    }

    public function testAPastDayFindsANoteAttachedUnderTheLegacyLeadNamespace(): void
    {
        $lead = $this->lead(editedDaysAgo: 5, notedToday: true);

        $this->attachMessage(
            $lead,
            SystemModules::getLegacyNamespace(Lead::class),
            $lead->companies_id,
            Carbon::now()->subDay(),
        );

        $result = $this->tool()->__invoke(since: 'yesterday', types: ['lead'], limit: 100);

        $this->assertContains($lead->getId(), array_column($result['lead']['records'], 'lead_id'));
    }

    public function testAPastDayIgnoresAMessageFromAnotherCompanyOfTheReadScope(): void
    {
        $other = Companies::factory()->create();
        $foreign = $this->lead(editedDaysAgo: 5, notedToday: false);
        $own = $this->lead(editedDaysAgo: 5, notedToday: false);

        $this->attachMessage($foreign, Lead::class, (int) $other->getId(), Carbon::now()->subDay());
        $this->attachMessage($own, Lead::class, $own->companies_id, Carbon::now()->subDay());

        $scope = CompanyScope::withCompanies(
            app(Apps::class),
            $this->company(),
            [(int) $other->getId()],
            $this->user(),
        );
        $result = new ListRecentActivityTool()
            ->withContext(app(Apps::class), $this->company(), $this->user(), scope: $scope)
            ->__invoke(since: 'yesterday', types: ['lead'], limit: 100);

        $ids = array_column($result['lead']['records'], 'lead_id');
        $this->assertContains($own->getId(), $ids);
        $this->assertNotContains($foreign->getId(), $ids, 'A message from company B is not activity on company A\'s lead');
    }

    public function testRejectsAnUnknownWindow(): void
    {
        $result = $this->tool()->__invoke(since: 'last tuesday');

        $this->assertArrayHasKey('error', $result);
        $this->assertSame('invalid_args', $result['outcome'] ?? null);
    }

    public function testSearchLeadsAndDealsCountANoteAsMovement(): void
    {
        $noted = $this->lead(editedDaysAgo: 3, notedToday: true);
        $idle = $this->lead(editedDaysAgo: 3, notedToday: false);

        $leads = new SearchLeadsTool()
            ->withContext(app(Apps::class), $this->company(), $this->user())
            ->__invoke(status: 'all', updated_since: 'today', limit: 100);

        $ids = array_column($leads['leads'], 'lead_id');
        $this->assertContains($noted->getId(), $ids);
        $this->assertNotContains($idle->getId(), $ids);

        $deal = Deal::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($this->company()->getId())
            ->create();
        $this->editedAt($deal, Carbon::now()->subDays(3));
        $this->stamp($deal, Carbon::now());

        $deals = new SearchDealsTool()
            ->withContext(app(Apps::class), $this->company(), $this->user())
            ->__invoke(status: 'all', updated_since: 'today', limit: 100);

        $this->assertContains($deal->getId(), array_column($deals['deals'], 'deal_id'));
    }

    public function testALeadWithARecentNoteIsNotStale(): void
    {
        $noted = $this->lead(editedDaysAgo: 10, notedToday: true);
        $idle = $this->lead(editedDaysAgo: 10, notedToday: false);

        $result = new ListStaleLeadsTool()
            ->withContext(app(Apps::class), $this->company(), $this->user())
            ->__invoke(idle_days: 7, limit: 100);

        $ids = array_column($result['leads'], 'lead_id');
        $this->assertNotContains($noted->getId(), $ids);
        $this->assertContains($idle->getId(), $ids);
    }

    private function lead(int $editedDaysAgo, bool $notedToday): Lead
    {
        $lead = Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), $this->company()->getId())
            ->create(['status' => 0]);

        $this->editedAt($lead, Carbon::now()->subDays($editedDaysAgo));

        if ($notedToday) {
            $this->stamp($lead, Carbon::now());
        }

        return $lead;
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

    /**
     * Straight into the table: the observer would stamp the record, and these tests are about what
     * the history read finds without the stamp.
     */
    private function attachMessage(
        Model $record,
        string $module,
        int $companyId,
        Carbon $at
    ): void {
        AppModuleMessage::query()->toBase()->insert([
            'message_id' => random_int(100000000, 999999999),
            'message_types_id' => 0,
            'apps_id' => $record->apps_id,
            'companies_id' => $companyId,
            'system_modules' => $module,
            'entity_id' => $record->getId(),
            'created_at' => $at,
            'updated_at' => $at,
            'is_deleted' => 0,
        ]);
    }

    private function editedAt(Model $record, Carbon $at): void
    {
        $record::query()->whereKey($record->getKey())->toBase()->update(['updated_at' => $at]);
    }

    private function tool(): ListRecentActivityTool
    {
        return new ListRecentActivityTool()->withContext(app(Apps::class), $this->company(), $this->user());
    }

    private function user(): Users
    {
        return auth()->user();
    }

    private function company(): Companies
    {
        return $this->user()->getCurrentCompany();
    }
}
