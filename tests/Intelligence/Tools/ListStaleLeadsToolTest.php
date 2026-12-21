<?php

declare(strict_types=1);

namespace Tests\Intelligence\Tools;

use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\ListStaleLeadsTool;
use Tests\TestCase;
use Tests\Traits\MakesLeadStatuses;

class ListStaleLeadsToolTest extends TestCase
{
    use MakesLeadStatuses;

    public function testListsOnlyStaleOpenLeads(): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        $stale = Lead::factory()->withAppId($app->getId())->withCompanyId($company->getId())->create([
            'title' => 'Stale open lead ' . uniqid(),
            'status' => 0,
        ]);
        $this->backdate($stale, 30);

        $fresh = Lead::factory()->withAppId($app->getId())->withCompanyId($company->getId())->create([
            'title' => 'Fresh lead ' . uniqid(),
            'status' => 0,
        ]);

        $closed = Lead::factory()->withAppId($app->getId())->withCompanyId($company->getId())->create([
            'title' => 'Closed stale lead ' . uniqid(),
            'leads_status_id' => self::lostLeadStatusId(),
        ]);
        $this->backdate($closed, 30);

        $result = new ListStaleLeadsTool()
            ->withContext($app, $company, $user)
            ->__invoke(idle_days: 7, limit: 100);

        $ids = array_column($result['leads'], 'lead_id');

        $this->assertContains($stale->getId(), $ids, 'stale open lead should be listed');
        $this->assertNotContains($fresh->getId(), $ids, 'recently updated lead should be excluded');
        $this->assertNotContains($closed->getId(), $ids, 'closed lead should be excluded');

        $row = collect($result['leads'])->firstWhere('lead_id', $stale->getId());
        $this->assertSame(7, $result['idle_days_threshold']);
        $this->assertGreaterThanOrEqual(7, $row['days_since_last_update']);
        $this->assertArrayHasKey('follow_up_count', $row);
        $this->assertFalse($row['is_handed_off']);
    }

    public function testAbandonedLeadsAreLeftOutUnlessTheAgentRaisesMaxIdleDays(): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        $cold = Lead::factory()->withAppId($app->getId())->withCompanyId($company->getId())->create([
            'status' => 0,
        ]);
        $this->backdate($cold, 30);

        $abandoned = Lead::factory()->withAppId($app->getId())->withCompanyId($company->getId())->create([
            'status' => 0,
        ]);
        $this->backdate($abandoned, 500);

        $tool = new ListStaleLeadsTool()->withContext($app, $company, $user);

        $default = $tool->__invoke(idle_days: 7, limit: 100);
        $defaultIds = array_column($default['leads'], 'lead_id');

        $this->assertSame(90, $default['max_idle_days']);
        $this->assertContains($cold->getId(), $defaultIds);
        $this->assertNotContains($abandoned->getId(), $defaultIds);

        $widened = $tool->__invoke(idle_days: 7, limit: 100, max_idle_days: 600);
        $widenedIds = array_column($widened['leads'], 'lead_id');

        $this->assertSame(600, $widened['max_idle_days']);
        $this->assertContains($abandoned->getId(), $widenedIds);
    }

    public function testMaxIdleDaysBelowIdleDaysIsRaisedToIt(): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        $result = new ListStaleLeadsTool()
            ->withContext($app, $company, $user)
            ->__invoke(idle_days: 30, max_idle_days: 10);

        $this->assertSame(30, $result['max_idle_days']);
    }

    public function testOwnerFilterNarrowsResults(): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        $owned = Lead::factory()->withAppId($app->getId())->withCompanyId($company->getId())->create([
            'status' => 0,
            'leads_owner_id' => $user->getId(),
        ]);
        $this->backdate($owned, 30);

        $unowned = Lead::factory()->withAppId($app->getId())->withCompanyId($company->getId())->create([
            'status' => 0,
            'leads_owner_id' => 0,
        ]);
        $this->backdate($unowned, 30);

        $result = new ListStaleLeadsTool()
            ->withContext($app, $company, $user)
            ->__invoke(idle_days: 7, owner: $user->email, limit: 100);

        $ids = array_column($result['leads'], 'lead_id');

        $this->assertContains($owned->getId(), $ids);
        $this->assertNotContains($unowned->getId(), $ids);
    }

    private function backdate(Lead $lead, int $days): void
    {
        // Base builder, so neither updated_at nor last_activity_at is stamped with now.
        Lead::query()->where('id', $lead->getId())->toBase()->update([
            'updated_at' => Carbon::now()->subDays($days),
            'last_activity_at' => Carbon::now()->subDays($days),
        ]);
    }
}
