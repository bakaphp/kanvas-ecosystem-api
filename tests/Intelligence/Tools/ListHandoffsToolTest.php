<?php

declare(strict_types=1);

namespace Tests\Intelligence\Tools;

use Illuminate\Support\Carbon;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Models\LeadHandOffNotification;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\ListHandoffsTool;
use Kanvas\Users\Models\Users;
use Override;
use Tests\Concerns\SeedsLeadActivitySources;
use Tests\TestCase;

class ListHandoffsToolTest extends TestCase
{
    use SeedsLeadActivitySources;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedDealer();
        // 10:00 on Dec 22 at the dealer (New York).
        Carbon::setTestNow(Carbon::parse('2026-12-22 15:00:00', 'UTC'));
    }

    #[Override]
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function testDefaultsToTodayOnTheCompanyClock(): void
    {
        $today = $this->lead('2026-12-20 15:00:00');
        $lastNight = $this->lead('2026-12-20 15:00:00');
        $id = $this->handoff($today, '2026-12-22 14:00:00', reason: 'customer_request');
        LeadHandOffNotification::query()->whereKey($id)->update([
            'summary' => 'Wants to talk about financing.',
            'assigned_users_id' => $this->rep->getId(),
        ]);
        // Dec 22 in UTC, still 11pm on Dec 21 at the dealer.
        $this->handoff($lastNight, '2026-12-22 04:00:00');

        $result = $this->tool()->__invoke();

        $this->assertSame([$today->getId()], array_column($result['handoffs'], 'lead_id'));
        $this->assertSame(1, $result['total_matching']);
        $this->assertSame(['human' => 1], $result['by_type']);

        $row = $result['handoffs'][0];
        $this->assertFalse($row['is_repeat']);
        $this->assertSame('customer_request', $row['reason']);
        $this->assertSame('Wants to talk about financing.', $row['summary']);
        $this->assertSame($this->rep->fullName(), $row['assigned_to']);
        $this->assertSame('2026-12-22T09:00:00-05:00', $row['handed_off_at']);

        $yesterday = $this->tool()->__invoke(handed_off_since: 'yesterday');
        $this->assertSame([$lastNight->getId()], array_column($yesterday['handoffs'], 'lead_id'));
    }

    public function testALeadHandedOffTwiceCountsOnceByItsNewestHandoff(): void
    {
        $lead = $this->lead('2026-12-20 15:00:00');
        $this->handoff($lead, '2026-12-22 13:00:00', reason: 'first');
        $this->handoff($lead, '2026-12-22 14:00:00', 2, 'second');

        $result = $this->tool()->__invoke();

        $this->assertSame(1, $result['total_matching']);
        $this->assertSame(['second'], array_column($result['handoffs'], 'reason'));
        $this->assertTrue($result['handoffs'][0]['is_repeat']);
    }

    public function testTheLimitDoesNotCapTheTotal(): void
    {
        $this->handoff($this->lead('2026-12-20 15:00:00'), '2026-12-22 13:00:00');
        $newest = $this->lead('2026-12-20 15:00:00');
        $this->handoff($newest, '2026-12-22 14:00:00');

        $result = $this->tool()->__invoke(limit: 1);

        $this->assertSame([$newest->getId()], array_column($result['handoffs'], 'lead_id'));
        $this->assertSame(2, $result['total_matching']);
    }

    public function testRepFilterUsesTheAssigneeAndFallsBackToTheOwner(): void
    {
        $other = Users::factory()->create(['firstname' => 'Zorana', 'lastname' => 'Quillfeather']);
        $assigned = $this->lead('2026-12-20 15:00:00');
        $id = $this->handoff($assigned, '2026-12-22 14:00:00');
        LeadHandOffNotification::query()->whereKey($id)->update(['assigned_users_id' => $other->getId()]);

        $ownedOnly = $this->lead('2026-12-20 15:00:00', owner: $other);
        $this->handoff($ownedOnly, '2026-12-22 13:00:00');

        $reassigned = $this->lead('2026-12-20 15:00:00', owner: $other);
        $id = $this->handoff($reassigned, '2026-12-22 12:00:00');
        LeadHandOffNotification::query()->whereKey($id)->update(['assigned_users_id' => $this->rep->getId()]);

        $result = $this->tool()->__invoke(rep: 'Zorana Quillfeather');

        $this->assertSame(
            [$assigned->getId(), $ownedOnly->getId()],
            array_column($result['handoffs'], 'lead_id')
        );
    }

    public function testLeavesOutOtherCompaniesAndDeletedLeads(): void
    {
        $otherCompany = Companies::factory()->create(['users_id' => $this->rep->getId()]);
        $this->handoff($this->lead('2026-12-20 15:00:00', $otherCompany), '2026-12-22 14:00:00');

        $deleted = $this->lead('2026-12-20 15:00:00');
        $this->handoff($deleted, '2026-12-22 14:00:00');
        $deleted->softDelete();

        $result = $this->tool()->__invoke();

        $this->assertSame(0, $result['total_matching']);
        $this->assertSame([], $result['handoffs']);
        $this->assertArrayHasKey('message', $result);
    }

    public function testABadDateNamesTheToolsOwnParameter(): void
    {
        $result = $this->tool()->__invoke(handed_off_since: 'last tuesday');

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('handed_off_since', $result['message']);
    }

    public function testRefusesOnACustomerFacingAgent(): void
    {
        $agent = $this->createStub(Agent::class);
        $agent->method('conversesWithCustomer')->willReturn(true);

        $result = new ListHandoffsTool()
            ->withContext($this->kanvasApp, $this->company, $this->rep, $agent)
            ->__invoke();

        $this->assertSame('error', $result['status']);
        $this->assertArrayNotHasKey('handoffs', $result);
    }

    private function tool(): ListHandoffsTool
    {
        return new ListHandoffsTool()->withContext($this->kanvasApp, $this->company, $this->rep);
    }
}
