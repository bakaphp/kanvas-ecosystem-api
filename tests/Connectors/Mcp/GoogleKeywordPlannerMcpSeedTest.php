<?php

declare(strict_types=1);

namespace Tests\Connectors\Mcp;

use Kanvas\Connectors\Mcp\DataTransferObject\McpServerConfig;
use Kanvas\Connectors\Mcp\Enums\McpAuthEnum;
use Kanvas\NervousSystem\Capability\Models\Tool;
use PHPUnit\Framework\Attributes\Group;

/**
 * The two migrations that seed Google Keyword Planner (an Apify Actor behind Apify's hosted MCP server). The URL's
 * `?tools=` is what keeps Apify's default catalogue (Actor search, docs, the RAG browser) out of the agent's
 * tool list, so it is pinned here.
 *
 * Serial: the rows are global (`apps_id = 0`), and deleting one takes a lock that parallel processes inserting
 * agents and grants collide with.
 */
#[Group('serial')]
final class GoogleKeywordPlannerMcpSeedTest extends McpSeedTestCase
{
    protected const string INTEGRATION_MIGRATION = 'Workflow/2026_10_24_110000_add_google_keyword_planner_mcp_integration';

    protected const string TOOL_MIGRATION = 'Intelligence/2026_10_24_110001_add_google_keyword_planner_mcp_tool';

    protected const string SLUG = 'google_keyword_planner_mcp';

    protected const string TITLE = 'Google Keyword Planner';

    public function testTheRowPinsTheActorAndOffersOAuthOrAnApifyToken(): void
    {
        $this->seedServer();

        $config = McpServerConfig::fromIntegration($this->integration());

        $this->assertSame('https://mcp.apify.com/?tools=smacient/google-keyword-planner-mcp', $config->url);
        $this->assertFalse($config->urlPerConnection);
        $this->assertSame('gkp', $config->prefix);
        $this->assertNull($config->authHeader);
        $this->assertNull($config->authQueryParam);
        $this->assertSame(60000, $config->timeoutMs);
        $this->assertTrue($config->supports(McpAuthEnum::OAUTH));
        $this->assertTrue($config->supports(McpAuthEnum::BEARER));
        $this->assertFalse($config->supports(McpAuthEnum::NONE));
        $this->assertSame(['full_api_access'], $config->oauth['scopes']);
        $this->assertSame([], $config->exclude);
        $this->assertSame([], $config->asyncJobs);
    }

    public function testAnAgentConnectsWithAPastedToken(): void
    {
        $this->seedServer();
        $agent = $this->makeAgent();

        $this->assertSame(2, $this->connectAgent($agent, $this->tool(), token: 'apify_api_token'));

        $credentials = $this->credentials($agent, $this->integration());
        $this->assertSame('apify_api_token', $credentials->rawToken());
        $this->assertFalse($credentials->isOAuthGrant());
    }
}
