<?php

declare(strict_types=1);

namespace Tests\Connectors\Mcp;

use Kanvas\Connectors\Mcp\DataTransferObject\McpServerConfig;
use Kanvas\Connectors\Mcp\Enums\McpAuthEnum;
use PHPUnit\Framework\Attributes\Group;

/**
 * The two migrations that seed the public ad libraries (ScrapeCreators) as an MCP server — OAuth beside a key in
 * the vendor's `x-api-key` header, the Apollo shape.
 *
 * Serial: the rows are global (`apps_id = 0`), and deleting one takes a lock that parallel processes inserting
 * agents and grants collide with.
 */
#[Group('serial')]
final class ScrapeCreatorsAdLibraryMcpSeedTest extends McpSeedTestCase
{
    protected const string INTEGRATION_MIGRATION = 'Workflow/2026_10_24_120000_add_scrapecreators_ad_library_mcp_integration';

    protected const string TOOL_MIGRATION = 'Intelligence/2026_10_24_120001_add_scrapecreators_ad_library_mcp_tool';

    protected const string SLUG = 'scrapecreators_ad_library_mcp';

    protected const string TITLE = 'Ad Libraries (ScrapeCreators)';

    public function testTheServerOffersOAuthAndAKeyInTheVendorsHeader(): void
    {
        $this->seedServer();

        $config = McpServerConfig::fromIntegration($this->integration());

        $this->assertSame('https://api.scrapecreators.com/mcp', $config->url);
        $this->assertFalse($config->urlPerConnection);
        $this->assertSame('adlib', $config->prefix);
        $this->assertSame('x-api-key', $config->authHeader);
        $this->assertNull($config->authQueryParam);
        $this->assertSame(60000, $config->timeoutMs);
        $this->assertTrue($config->supports(McpAuthEnum::OAUTH));
        $this->assertTrue($config->supports(McpAuthEnum::BEARER));
        $this->assertFalse($config->supports(McpAuthEnum::NONE));
        $this->assertSame(['mcp:tools'], $config->oauth['scopes']);
        $this->assertSame([], $config->exclude);
        $this->assertSame([], $config->asyncJobs);
    }

    public function testAnAgentConnectsWithAPastedKey(): void
    {
        $this->seedServer();
        $agent = $this->makeAgent();

        $this->assertSame(2, $this->connectAgent($agent, $this->tool(), token: 'sc-key'));

        $credentials = $this->credentials($agent, $this->integration());
        $this->assertSame('sc-key', $credentials->rawToken());
        $this->assertFalse($credentials->isOAuthGrant());
    }
}
