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
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\ListRecentActivityTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\ListStaleLeadsTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SearchDealsTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SearchLeadsTool;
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

    public function testARecordNotStampedSinceTheColumnWasAddedFallsBackToUpdatedAt(): void
    {
        $lead = $this->lead(editedDaysAgo: 3, notedToday: false);
        Lead::query()
            ->whereKey($lead->getId())
            ->toBase()
            ->update(['updated_at' => Carbon::now(), 'last_activity_at' => null]);

        $leads = new SearchLeadsTool()
            ->withContext(app(Apps::class), $this->company(), $this->user())
            ->__invoke(status: 'all', updated_since: 'today', limit: 100);
        $recent = $this->tool()->__invoke(since: 'today', types: ['lead'], limit: 100);

        $this->assertContains($lead->getId(), array_column($leads['leads'], 'lead_id'));
        $byId = array_column($recent['lead']['records'], null, 'lead_id');
        $this->assertArrayHasKey($lead->getId(), $byId);
        $this->assertNotNull($byId[$lead->getId()]['last_activity_at']);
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

    private function stamp(Model $record, Carbon $at): void
    {
        $record->refresh()->recordActivity($at);
    }

    /**
     * Base builder, so neither column is stamped with now: the record last moved at $at.
     */
    private function editedAt(Model $record, Carbon $at): void
    {
        $record::query()
            ->whereKey($record->getKey())
            ->toBase()
            ->update(['updated_at' => $at, 'last_activity_at' => $at]);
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
