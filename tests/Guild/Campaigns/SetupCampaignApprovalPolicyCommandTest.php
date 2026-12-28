<?php

declare(strict_types=1);

namespace Tests\Guild\Campaigns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\PendingCommand;
use Kanvas\Approvals\Models\ApprovalPolicy;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Campaigns\Approvals\CampaignApprovalHandler;
use Kanvas\Guild\Campaigns\Approvals\CampaignApprovalPolicyService;
use Kanvas\Guild\Campaigns\Models\Campaign;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\ForgetsApprovalModuleIds;

#[Group('serial')]
final class SetupCampaignApprovalPolicyCommandTest extends TestCase
{
    use DatabaseTransactions;
    use ForgetsApprovalModuleIds;

    protected $connectionsToTransact = ['mysql', 'crm', 'ecosystem', 'intelligence'];

    private Apps $tenant;
    private Companies $sender;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(Apps::class);
        $this->sender = Companies::factory()->create();
        $this->forgetApprovalModuleIds(Campaign::class);
    }

    public function testCreatesTheDefaultCompanyOwnerPolicy(): void
    {
        $this->runSetup()->assertSuccessful();

        $policy = $this->policy();

        $this->assertSame(CampaignApprovalHandler::class, $policy->handler);
        $this->assertSame(CampaignApprovalPolicyService::DEFAULT_EXPIRY_HOURS, $policy->expires_after_hours);
        $this->assertSame('company_owner', $policy->steps[0]['resolver']);
        $this->assertSame([], $policy->steps[0]['config']);
        $this->assertSame(1, $policy->steps[0]['required_approvals']);
        $this->assertTrue($policy->allow_authority_override);
    }

    public function testARoleResolverStoresTheRoleApprovalsAndExpiry(): void
    {
        $this->runSetup([
            '--resolver' => 'role',
            '--role' => 'Marketing',
            '--approvals' => 2,
            '--expires-hours' => 24,
        ])->assertSuccessful();

        $policy = $this->policy();

        $this->assertSame('role', $policy->steps[0]['resolver']);
        $this->assertSame(['role' => 'Marketing'], $policy->steps[0]['config']);
        $this->assertSame(2, $policy->steps[0]['required_approvals']);
        $this->assertSame(24, $policy->expires_after_hours);
    }

    public function testARerunLeavesTheExistingPolicyAsItIs(): void
    {
        $this->runSetup()->assertSuccessful();

        $this->runSetup(['--approvals' => 3])
            ->expectsOutputToContain('already existed')
            ->assertSuccessful();

        $this->assertSame(1, $this->policies()->count());
        $this->assertSame(1, $this->policy()->steps[0]['required_approvals']);
    }

    public function testRefusesAMissingCompany(): void
    {
        $this->artisan('kanvas:campaigns-setup-approval-policy', ['--app' => $this->tenant->getId()])
            ->expectsOutputToContain('Pass --app and --company')
            ->assertFailed();

        $this->assertSame(0, $this->policies()->count());
    }

    public function testRefusesAnUnknownResolver(): void
    {
        $this->runSetup(['--resolver' => 'nobody'])
            ->expectsOutputToContain('Unknown resolver "nobody"')
            ->assertFailed();

        $this->assertSame(0, $this->policies()->count());
    }

    public function testRefusesTheRoleResolverWithoutARole(): void
    {
        $this->runSetup(['--resolver' => 'role'])
            ->expectsOutputToContain('needs --role')
            ->assertFailed();

        $this->assertSame(0, $this->policies()->count());
    }

    private function runSetup(array $options = []): PendingCommand
    {
        return $this->artisan('kanvas:campaigns-setup-approval-policy', [
            '--app' => $this->tenant->getId(),
            '--company' => $this->sender->getId(),
            ...$options,
        ]);
    }

    private function policies(): Builder
    {
        return ApprovalPolicy::query()
            ->where('apps_id', $this->tenant->getId())
            ->where('companies_id', $this->sender->getId())
            ->where('approval_type', CampaignApprovalPolicyService::APPROVAL_TYPE);
    }

    private function policy(): ApprovalPolicy
    {
        return $this->policies()->firstOrFail();
    }
}
