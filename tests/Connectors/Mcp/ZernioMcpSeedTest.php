<?php

declare(strict_types=1);

namespace Tests\Connectors\Mcp;

use Illuminate\Support\Facades\DB;
use Kanvas\Connectors\Mcp\DataTransferObject\McpServerConfig;
use Kanvas\Connectors\Mcp\Enums\McpAuthEnum;
use PHPUnit\Framework\Attributes\Group;

#[Group('serial')]
final class ZernioMcpSeedTest extends McpSeedTestCase
{
    protected const string INTEGRATION_MIGRATION = 'Workflow/2026_12_21_100000_add_zernio_mcp_integration';

    protected const string TOOL_MIGRATION = 'Intelligence/2026_12_21_100001_add_zernio_mcp_tool';

    protected const string SLUG = 'zernio_mcp';

    protected const string TITLE = 'Zernio';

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

        $this->assertSame('https://mcp.zernio.com/v2/mcp', $config->url);
        $this->assertFalse($config->urlPerConnection);
        $this->assertSame('zernio', $config->prefix);
        $this->assertNull($config->authHeader);
        $this->assertNull($config->authQueryParam);
        $this->assertSame(20000, $config->timeoutMs);
        $this->assertTrue($config->supports(McpAuthEnum::OAUTH));
        $this->assertTrue($config->supports(McpAuthEnum::BEARER));
        $this->assertFalse($config->supports(McpAuthEnum::NONE));
        $this->assertSame([], $config->asyncJobs);
        $this->assertFalse($config->isExcluded('zernio_create_post'));
    }

    public function testTheGrantedScopeLeavesOutEveryFinancialWrite(): void
    {
        $this->seedServer();

        $config = McpServerConfig::fromIntegration($this->integration());
        $scopes = $config->oauth['scopes'];

        foreach (['ads:write', 'commerce:write', 'money:write', 'campaigns:write', 'analytics:write'] as $dangerous) {
            $this->assertNotContains($dangerous, $scopes);
        }

        $nonFinancialWrites = [
            'posts:write',
            'accounts:write',
            'messaging:write',
            'automations:write',
            'calendar:write',
            'files:write',
        ];

        foreach ($nonFinancialWrites as $safeWrite) {
            $this->assertContains($safeWrite, $scopes);
        }

        $this->assertContains('money:read', $scopes);
    }

    public function testAnAgentConnectsWithAPastedToken(): void
    {
        $this->seedServer();
        $agent = $this->makeAgent();

        $this->assertSame(2, $this->connectAgent($agent, $this->tool(), token: 'zernio-token'));

        $credentials = $this->credentials($agent, $this->integration());
        $this->assertSame('zernio-token', $credentials->rawToken());
        $this->assertFalse($credentials->isOAuthGrant());
    }
}
