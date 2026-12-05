<?php

declare(strict_types=1);

namespace Tests\Connectors\Mcp;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Kanvas\NervousSystem\Capability\Enums\ToolTypeEnum;
use Kanvas\NervousSystem\Capability\Models\Tool;
use Kanvas\Workflow\Models\Integrations;

/**
 * The pair of migrations that seed one MCP server: its `integrations` row and its catalog row. They run here
 * rather than being read back, because CI builds its database from the setup commands.
 *
 * Every subclass needs `#[Group('serial')]` of its own (PHP attributes are not inherited): the rows are global
 * (`apps_id = 0`), and deleting one takes a lock that parallel processes inserting agents and grants collide with.
 */
abstract class McpSeedTestCase extends McpTestCase
{
    protected const string INTEGRATION_MIGRATION = '';

    protected const string TOOL_MIGRATION = '';

    protected const string SLUG = '';

    protected const string TITLE = '';

    protected const bool SHIPS_ACTIVE = true;

    protected function setUp(): void
    {
        parent::setUp();

        DB::connection('intelligence')->table('nervous_system_tools')->where('name', static::TITLE)->delete();
        DB::connection('workflow')->table('integrations')->where('name', static::SLUG)->delete();
    }

    public function testUpSeedsTheServerAndItsCatalogRow(): void
    {
        $this->seedServer();

        $integration = $this->integration();
        $tool = $this->tool();

        $this->assertSame('mcp', $integration->type);
        $this->assertSame($integration->getId(), $tool->integrations_id);
        $this->assertSame(ToolTypeEnum::MCP->value, $tool->tool_type);
        $this->assertSame(['neuron'], $tool->frameworks);
        $this->assertSame(static::SHIPS_ACTIVE ? 1 : 0, (int) $tool->is_active);
    }

    public function testRunningUpTwiceSeedsEachRowOnce(): void
    {
        $this->seedServer();
        $this->seedServer();

        $this->assertSame(1, DB::connection('workflow')->table('integrations')->where('name', static::SLUG)->count());
        $this->assertSame(1, DB::connection('intelligence')->table('nervous_system_tools')->where('name', static::TITLE)->count());
    }

    public function testTheCatalogRowIsNotSeededWithoutTheServerItPointsAt(): void
    {
        $this->migration(static::TOOL_MIGRATION)->up();

        $this->assertSame(0, DB::connection('intelligence')->table('nervous_system_tools')->where('name', static::TITLE)->count());
    }

    public function testDownRemovesBothRows(): void
    {
        $this->seedServer();

        $this->migration(static::TOOL_MIGRATION)->down();
        $this->migration(static::INTEGRATION_MIGRATION)->down();

        $this->assertSame(0, DB::connection('intelligence')->table('nervous_system_tools')->where('name', static::TITLE)->count());
        $this->assertSame(0, DB::connection('workflow')->table('integrations')->where('name', static::SLUG)->count());
    }

    protected function seedServer(): void
    {
        $this->migration(static::INTEGRATION_MIGRATION)->up();
        $this->migration(static::TOOL_MIGRATION)->up();
    }

    protected function integration(): Integrations
    {
        return Integrations::query()->where('name', static::SLUG)->where('apps_id', 0)->firstOrFail();
    }

    protected function tool(): Tool
    {
        return Tool::query()->where('name', static::TITLE)->where('apps_id', 0)->firstOrFail();
    }

    private function migration(string $name): Migration
    {
        return require database_path('migrations/' . $name . '.php');
    }
}
