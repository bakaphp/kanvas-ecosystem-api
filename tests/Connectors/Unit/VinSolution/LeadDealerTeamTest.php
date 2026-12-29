<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\VinSolution;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Connectors\VinSolution\DataTransferObject\Lead as VinSolutionLead;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Guild\Customers\DataTransferObject\People;
use Kanvas\Users\Models\UserConfig;
use Kanvas\Users\Models\Users;
use Tests\TestCaseUnit;

final class LeadDealerTeamTest extends TestCaseUnit
{
    use DatabaseTransactions;

    protected $connectionsToTransact = ['mysql', 'ecosystem'];

    public function testTheLeadManagerIsTheManagerOnTheDealerTeam(): void
    {
        $team = [
            ['UserId' => 1, 'FullName' => 'Rita Rep', 'RoleName' => 'Sales Rep'],
            ['UserId' => 2, 'FullName' => 'Mark Manager', 'RoleName' => 'Manager '],
        ];

        $this->assertSame('Mark Manager', VinSolutionLead::getManagerName($team));
        $this->assertNull(VinSolutionLead::getManagerName([$team[0]]));
        $this->assertSame('Rita Rep', VinSolutionLead::getSalesRep($team)['FullName']);
    }

    public function testBdAgentNameIsTrimmedAndAbsentWithoutAnAgent(): void
    {
        $team = [['FullName' => 'Mark Manager', 'RoleName' => 'Manager']];
        $this->assertNull(VinSolutionLead::getBdAgentName($team));

        $team[] = ['FullName' => '  Bea Agent  ', 'RoleName' => 'BD Agent'];
        $this->assertSame('Bea Agent', VinSolutionLead::getBdAgentName($team));
    }

    public function testOnlyTheBdAgentRoleIgnoresCaseAndExtraSpaces(): void
    {
        $team = [
            ['FullName' => 'Bea Agent', 'RoleName' => '  bd   AGENT  '],
            ['FullName' => 'Other Rep', 'RoleName' => 'Sales   Rep'],
            ['FullName' => 'Other Manager', 'RoleName' => 'manager'],
            ['FullName' => 'Rita Rep', 'RoleName' => 'Sales Rep'],
            ['FullName' => 'Mark Manager', 'RoleName' => 'Manager '],
        ];

        $this->assertSame('Bea Agent', VinSolutionLead::getBdAgentName($team));
        $this->assertSame('Rita Rep', VinSolutionLead::getSalesRep($team)['FullName']);
        $this->assertSame('Mark Manager', VinSolutionLead::getManagerName($team));
    }

    public function testBlankBdAgentNameReturnsNull(): void
    {
        $team = [['FullName' => '   ', 'RoleName' => 'BD Agent']];

        $this->assertNull(VinSolutionLead::getBdAgentName($team));
    }

    public function testFirstBdAgentIsReturnedWithTheOriginalMemberDetails(): void
    {
        $team = [['UserId' => 1, 'RoleName' => 'Sales Rep']];
        $this->assertSame([
            'UserId' => null,
            'FullName' => null,
            'RoleName' => null,
        ], VinSolutionLead::getBdAgent($team));

        $team[] = ['UserId' => 2, 'FullName' => 'Bea Agent', 'RoleName' => '  bD   AGENT '];
        $team[] = ['UserId' => 3, 'FullName' => 'Second Agent', 'RoleName' => 'BD Agent'];
        $this->assertSame($team[1], VinSolutionLead::getBdAgent($team));
    }

    public function testResolutionUsesTheHighestMatchingUserIdForTheCompany(): void
    {
        $company = $this->company();
        $this->assertNull(VinSolutionLead::resolveDealerTeamUserId($company, null));
        $this->assertNull(VinSolutionLead::resolveDealerTeamUserId($company, ''));
        $this->assertNull(VinSolutionLead::resolveDealerTeamUserId($company, 42));

        $first = $this->mappedUser($company, 42);
        $this->assertSame($first->getId(), VinSolutionLead::resolveDealerTeamUserId($company, '42'));
        $second = $this->mappedUser($company, 42);
        $other = new Companies();
        $other->id = $company->getId() + 1;
        $this->mappedUser($other, 42);
        $this->assertSame($second->getId(), VinSolutionLead::resolveDealerTeamUserId($company, 42));
    }

    public function testCompanyTwelveDoesNotMatchCompanyOneHundredTwenty(): void
    {
        $company = new Companies();
        $company->id = 12;
        $other = new Companies();
        $other->id = 120;
        $user = $this->mappedUser($company, 42);
        $otherUser = $this->mappedUser($other, 42);

        $this->assertGreaterThan($user->getId(), $otherUser->getId());
        $this->assertSame($user->getId(), VinSolutionLead::resolveDealerTeamUserId($company, 42));
    }

    public function testAgentFollowsOnceWithoutReplacingTheSalesRep(): void
    {
        $company = $this->company();
        $rep = $this->mappedUser($company, 41);
        $agent = $this->mappedUser($company, 42);
        $member = ['UserId' => 42, 'FullName' => ' Bea Agent ', 'RoleName' => 'BD Agent'];
        $lead = $this->lead($company, [
            ['UserId' => 41, 'RoleName' => 'Sales Rep'],
            $member,
            $member,
        ]);

        $this->assertSame($rep->getId(), $lead->leads_owner_id);
        $this->assertSame([
            CustomFieldEnum::LEADS->value => 123,
            CustomFieldEnum::LEAD_BD_AGENT->value => 'Bea Agent',
            CustomFieldEnum::LEAD_BD_AGENT_USER_ID->value => $agent->getId(),
        ], $lead->custom_fields);
        $this->assertCount(1, $lead->followers);
        $this->assertTrue($agent->is($lead->followers[0]));

        $lead = $this->lead($company, [['UserId' => 42, 'RoleName' => 'Sales Rep'], $member]);
        $this->assertSame($agent->getId(), $lead->leads_owner_id);
        $this->assertSame([], $lead->followers);
    }

    public function testAgentCannotReplaceOrFollowTheImportingOwner(): void
    {
        $company = $this->company();
        $agent = $this->mappedUser($company, 42);
        $team = [['UserId' => 42, 'RoleName' => 'BD Agent'], ['UserId' => 99, 'RoleName' => 'Sales Rep']];
        $lead = $this->lead($company, $team);
        $this->assertSame($lead->user->getId(), $lead->leads_owner_id);
        $this->assertTrue($agent->is($lead->followers[0]));

        $lead = $this->lead($company, $team, $agent);
        $this->assertSame([], $lead->followers);
        $this->assertSame($agent->getId(), $lead->custom_fields[CustomFieldEnum::LEAD_BD_AGENT_USER_ID->value]);
    }

    public function testMissingUnmappedAndDeletedAgentsHaveNoFollowerOrUserId(): void
    {
        $company = $this->company();
        $lead = $this->lead($company, []);
        $this->assertSame([
            CustomFieldEnum::LEADS->value => 123,
            CustomFieldEnum::LEAD_BD_AGENT->value => null,
            CustomFieldEnum::LEAD_BD_AGENT_USER_ID->value => null,
        ], $lead->custom_fields);
        $this->assertSame([], $lead->followers);

        $deleted = $this->mappedUser($company, 42);
        Users::whereKey($deleted->getId())->update(['is_deleted' => 1]);
        $member = ['FullName' => 'Bea Agent', 'RoleName' => 'BD Agent'];
        foreach ([$member, $member + ['UserId' => 99], $member + ['UserId' => 42]] as $agent) {
            $lead = $this->lead($company, [$agent]);
            $this->assertSame([
                CustomFieldEnum::LEADS->value => 123,
                CustomFieldEnum::LEAD_BD_AGENT->value => 'Bea Agent',
                CustomFieldEnum::LEAD_BD_AGENT_USER_ID->value => null,
            ], $lead->custom_fields);
            $this->assertSame([], $lead->followers);
        }
    }

    private function company(): Companies
    {
        $company = new Companies();
        $company->id = random_int(100000000, 900000000);

        return $company;
    }

    private function mappedUser(Companies $company, int $vinId): Users
    {
        $user = Users::factory()->create();
        UserConfig::insert([
            'users_id' => $user->getId(),
            'name' => ConfigurationEnum::getUserKey($company, $user),
            'value' => (string) $vinId,
        ]);

        return $user;
    }

    private function lead(Companies $company, array $team, ?Users $user = null): VinSolutionLead
    {
        $user ??= Users::factory()->create();

        return VinSolutionLead::from([
            'app' => new Apps(),
            'branch' => new CompaniesBranches(),
            'user' => $user,
            'title' => 'Test Opp',
            'pipeline_stage_id' => 0,
            'people' => $this->createStub(People::class),
            ...VinSolutionLead::dealerTeamFields(
                $team,
                $company,
                $user,
                123
            ),
        ]);
    }
}
