<?php

declare(strict_types=1);

namespace Tests\Workflow\Unit;

use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Tests\TestCaseUnit;

final class IntegrationsCompanySyncStateTest extends TestCaseUnit
{
    public function testAConnectionWithoutStepsHasNoStateAndNoIssues(): void
    {
        $connection = new IntegrationsCompany(['config' => ['token' => 'abc']]);

        $this->assertNull($connection->getSyncState());
        $this->assertSame([], $connection->getSyncIssues());
    }

    public function testReadsTheStateAndIssuesFromConfig(): void
    {
        $connection = new IntegrationsCompany([
            'config' => [
                IntegrationsCompany::SYNC_STATE => 'synced',
                IntegrationsCompany::SYNC_ISSUES => ['Pipeline "Renewals" was refused', 42, null, 'Owner missing'],
            ],
        ]);

        $this->assertSame('synced', $connection->getSyncState());
        $this->assertSame(['Pipeline "Renewals" was refused', 'Owner missing'], $connection->getSyncIssues());
    }

    public function testIgnoresMalformedValues(): void
    {
        $connection = new IntegrationsCompany([
            'config' => [
                IntegrationsCompany::SYNC_STATE => ['synced'],
                IntegrationsCompany::SYNC_ISSUES => 'not a list',
            ],
        ]);

        $this->assertNull($connection->getSyncState());
        $this->assertSame([], $connection->getSyncIssues());
    }
}
