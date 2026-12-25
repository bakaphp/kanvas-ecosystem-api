<?php

declare(strict_types=1);

namespace Tests\Intelligence\Unit\Harness;

use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\OpenCode\Enums\ConfigurationEnum;
use Kanvas\Connectors\OpenCode\Services\CodingWorkspaceService;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Mockery;
use Tests\TestCase;

/**
 * Every path on a machine is built on this root, so a trailing slash or a blank setting here would
 * put `//` or `/agents` into every mirror, worktree and binary path at once.
 */
class CodingWorkspaceServiceTest extends TestCase
{
    public function testTheDefaultRootIsUsedWhenNothingIsConfigured(): void
    {
        $this->assertSame('/srv/kanvas', CodingWorkspaceService::rootFor($this->machine(appRoot: null)));
    }

    public function testABlankSettingIsTheDefault(): void
    {
        $this->assertSame('/srv/kanvas', CodingWorkspaceService::rootFor($this->machine(appRoot: '   ')));
    }

    public function testATrailingSlashIsDropped(): void
    {
        $this->assertSame('/Users/kanvasrun/srv', CodingWorkspaceService::rootFor($this->machine(appRoot: '/Users/kanvasrun/srv/')));
    }

    public function testTheMachinesOwnFolderWinsOverTheAppSetting(): void
    {
        $machine = $this->machine(appRoot: '/srv/kanvas', machineRoot: '/Users/max/.kanvas/');

        $this->assertSame('/Users/max/.kanvas', CodingWorkspaceService::rootFor($machine));
    }

    public function testABlankMachineFolderFallsBackToTheAppSetting(): void
    {
        $machine = $this->machine(appRoot: '/Users/kanvasrun/srv', machineRoot: ' ');

        $this->assertSame('/Users/kanvasrun/srv', CodingWorkspaceService::rootFor($machine));
    }

    private function machine(?string $appRoot, ?string $machineRoot = null): AgentMachine
    {
        $app = Mockery::mock(Apps::class)->makePartial();
        $app->shouldReceive('get')
            ->with(ConfigurationEnum::WORKSPACE_ROOT->value)
            ->andReturn($appRoot);

        $machine = new AgentMachine();
        $machine->workspace_root = $machineRoot;
        $machine->setRelation('app', $app);

        return $machine;
    }
}
