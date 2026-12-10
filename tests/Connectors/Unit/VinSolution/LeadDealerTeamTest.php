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
}
