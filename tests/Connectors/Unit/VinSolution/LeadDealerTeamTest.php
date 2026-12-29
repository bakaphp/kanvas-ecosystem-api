<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\VinSolution;

use Kanvas\Connectors\VinSolution\DataTransferObject\Lead as VinSolutionLead;
use Tests\TestCaseUnit;

final class LeadDealerTeamTest extends TestCaseUnit
{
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
}
