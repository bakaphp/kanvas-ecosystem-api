<?php

declare(strict_types=1);

namespace Tests\Connectors\Mcp;

use Kanvas\Connectors\Mcp\DataTransferObject\McpServerConfig;
use Kanvas\Connectors\Mcp\Enums\McpAuthEnum;
use PHPUnit\Framework\Attributes\Group;

/**
 * The two migrations that seed Google Trends (HasData) as an MCP server — the first row whose connection URL
 * carries a query string (`?apis=google_trends` narrows HasData's 68 tools to one), which the OAuth flow
 * also sends as the RFC 8707 resource.
 *
 * Serial: the rows are global (`apps_id = 0`), and deleting one takes a lock that parallel processes inserting
 * agents and grants collide with.
 */
#[Group('serial')]
final class GoogleTrendsMcpSeedTest extends McpSeedTestCase
{
    protected const string INTEGRATION_MIGRATION = 'Workflow/2026_10_24_100000_add_google_trends_mcp_integration';

    protected const string TOOL_MIGRATION = 'Intelligence/2026_10_24_100001_add_google_trends_mcp_tool';

    protected const string SLUG = 'google_trends_mcp';

    protected const string TITLE = 'Google Trends';

    public function testTheRowIsNarrowedToTheTrendsApiAndOffersOAuthOrAKeyInHasDataHeader(): void
    {
        $this->seedServer();

        $config = McpServerConfig::fromIntegration($this->integration());

        $this->assertSame('https://mcp.hasdata.com/api/mcp?apis=google_trends', $config->url);
        $this->assertFalse($config->urlPerConnection);
        $this->assertSame('gtrends', $config->prefix);
        $this->assertSame('x-api-key', $config->authHeader);
        $this->assertNull($config->authQueryParam);
        $this->assertSame(30000, $config->timeoutMs);
        $this->assertTrue($config->supports(McpAuthEnum::OAUTH));
        $this->assertTrue($config->supports(McpAuthEnum::BEARER));
        $this->assertFalse($config->supports(McpAuthEnum::NONE));
        $this->assertSame(['mcp:tools', 'offline_access'], $config->oauth['scopes']);
        $this->assertArrayNotHasKey('include_resource', $config->oauth);
        $this->assertSame([], $config->exclude);
        $this->assertSame([], $config->asyncJobs);
    }

    public function testAnAgentConnectsWithAPastedKey(): void
    {
        $this->seedServer();
        $agent = $this->makeAgent();

        $this->assertSame(2, $this->connectAgent($agent, $this->tool(), token: 'hasdata-key'));

        $credentials = $this->credentials($agent, $this->integration());
        $this->assertSame('hasdata-key', $credentials->rawToken());
        $this->assertFalse($credentials->isOAuthGrant());
    }
}
