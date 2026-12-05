<?php

declare(strict_types=1);

namespace Tests\Connectors\Mcp;

use Illuminate\Support\Facades\DB;
use Kanvas\Connectors\Mcp\DataTransferObject\McpServerConfig;
use Kanvas\Connectors\Mcp\Enums\McpAuthEnum;
use Kanvas\Exceptions\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The two migrations that seed the SalesAssist Console as an MCP server. They run here rather than being read
 * back, because CI builds its database from the setup commands and no other test depends on a seeded MCP row.
 *
 * Serial: the rows are global (`apps_id = 0`), and deleting one takes a lock that parallel processes inserting
 * agents and grants collide with.
 */
#[Group('serial')]
final class SalesAssistConsoleMcpSeedTest extends McpSeedTestCase
{
    protected const string INTEGRATION_MIGRATION = 'Workflow/2026_10_16_100000_add_salesassist_console_mcp_integration';

    protected const string TOOL_MIGRATION = 'Intelligence/2026_10_16_100001_add_salesassist_console_mcp_tool';

    protected const string SLUG = 'salesassist_console_mcp';

    protected const string TITLE = 'SalesAssist Console (MCP)';

    protected const bool SHIPS_ACTIVE = false;

    private const string SERVER = 'https://8.8.4.4/mcp';

    public function testTheServerIsBearerOnlyWithAnAddressPerConnection(): void
    {
        $this->seedServer();

        $config = McpServerConfig::fromIntegration($this->integration());

        $this->assertTrue($config->urlPerConnection);
        $this->assertNull($config->url);
        $this->assertSame('sa_console', $config->prefix);
        $this->assertSame(30000, $config->timeoutMs);
        $this->assertTrue($config->supports(McpAuthEnum::BEARER));
        $this->assertFalse($config->supports(McpAuthEnum::OAUTH));
        $this->assertFalse($config->supports(McpAuthEnum::NONE));
        $this->assertSame([], $config->asyncJobs);
    }

    public function testTheTitleIsUniqueAcrossEveryApp(): void
    {
        $this->seedServer();

        $this->assertSame(1, DB::connection('intelligence')->table('nervous_system_tools')->where('name', self::TITLE)->count());
    }

    public function testAnAgentConnectsWithTheKeyAndTheConsoleAddress(): void
    {
        $this->seedServer();
        $agent = $this->makeAgent();

        $this->assertSame(2, $this->connectAgent($agent, $this->tool(), serverUrl: self::SERVER));

        $credentials = $this->credentials($agent, $this->integration());
        $this->assertSame('agent-token', $credentials->rawToken());
        $this->assertSame(self::SERVER, $credentials->serverUrl());
    }

    #[DataProvider('refusedAddresses')]
    public function testAMissingPlainOrPrivateAddressIsRefusedBeforeAnythingIsGranted(?string $address): void
    {
        $this->seedServer();
        $agent = $this->makeAgent();
        $tool = $this->tool();

        try {
            $this->connectAgent($agent, $tool, serverUrl: $address);
            $this->fail('That address must be refused.');
        } catch (ValidationException) {
            // expected
        }

        $this->assertNull($this->grantFor($agent, $tool));
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function refusedAddresses(): array
    {
        return [
            'missing' => [null],
            'plain http' => ['http://8.8.4.4/mcp'],
            'private address' => ['https://10.0.0.5/mcp'],
        ];
    }
}
