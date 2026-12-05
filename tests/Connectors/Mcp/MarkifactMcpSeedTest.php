<?php

declare(strict_types=1);

namespace Tests\Connectors\Mcp;

use Illuminate\Support\Facades\DB;
use Kanvas\Connectors\Mcp\DataTransferObject\McpServerConfig;
use Kanvas\Connectors\Mcp\Enums\McpAuthEnum;
use PHPUnit\Framework\Attributes\Group;

#[Group('serial')]
final class MarkifactMcpSeedTest extends McpSeedTestCase
{
    protected const string INTEGRATION_MIGRATION = 'Workflow/2026_12_05_110000_add_markifact_mcp_integration';

    protected const string TOOL_MIGRATION = 'Intelligence/2026_12_05_110001_add_markifact_mcp_tool';

    protected const string SLUG = 'markifact_mcp';

    protected const string TITLE = 'Markifact';

    public function testTheCatalogRowIsFiledUnderMarketingAndAnalytics(): void
    {
        $this->seedServer();

        $categoryId = DB::connection('intelligence')->table('nervous_system_tool_categories')
            ->where('apps_id', 0)
            ->where('slug', 'marketing-analytics')
            ->value('id');

        $this->assertNotNull($categoryId);
        $this->assertSame((int) $categoryId, (int) $this->tool()->tool_category_id);
    }

    public function testTheServerOffersOAuthAndAPastedToken(): void
    {
        $this->seedServer();

        $config = McpServerConfig::fromIntegration($this->integration());

        $this->assertSame('https://api.markifact.com/mcp', $config->url);
        $this->assertFalse($config->urlPerConnection);
        $this->assertSame('markifact', $config->prefix);
        $this->assertNull($config->authHeader);
        $this->assertNull($config->authQueryParam);
        $this->assertSame(60000, $config->timeoutMs);
        $this->assertSame(['mcp'], $config->oauth['scopes']);
        $this->assertTrue($config->supports(McpAuthEnum::OAUTH));
        $this->assertTrue($config->supports(McpAuthEnum::BEARER));
        $this->assertFalse($config->supports(McpAuthEnum::NONE));
        $this->assertSame([], $config->asyncJobs);
        $this->assertFalse($config->isExcluded('markifact_run_write_operation'));
    }

    public function testAnAgentConnectsWithAPastedToken(): void
    {
        $this->seedServer();
        $agent = $this->makeAgent();

        $this->assertSame(2, $this->connectAgent($agent, $this->tool(), token: 'markifact-token'));

        $credentials = $this->credentials($agent, $this->integration());
        $this->assertSame('markifact-token', $credentials->rawToken());
        $this->assertFalse($credentials->isOAuthGrant());
    }
}
