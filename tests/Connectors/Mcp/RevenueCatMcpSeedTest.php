<?php

declare(strict_types=1);

namespace Tests\Connectors\Mcp;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Kanvas\Connectors\Mcp\DataTransferObject\McpServerConfig;
use Kanvas\Connectors\Mcp\Enums\McpAuthEnum;
use Kanvas\NervousSystem\Capability\Enums\ToolTypeEnum;
use Kanvas\NervousSystem\Capability\Models\Tool;
use Kanvas\Workflow\Models\Integrations;
use PHPUnit\Framework\Attributes\Group;

/**
 * The two migrations that seed RevenueCat as an MCP server: key only, because RevenueCat registers OAuth
 * clients by hand, and without the tools that change how the account itself is signed in to.
 *
 * Serial: the rows are global (`apps_id = 0`), and deleting one takes a lock that parallel processes inserting
 * agents and grants collide with.
 */
#[Group('serial')]
final class RevenueCatMcpSeedTest extends McpTestCase
{
    private const string INTEGRATION_MIGRATION = 'Workflow/2026_11_30_100000_add_revenuecat_mcp_integration';

    private const string TOOL_MIGRATION = 'Intelligence/2026_11_30_100001_add_revenuecat_mcp_tool';

    private const string SLUG = 'revenuecat_mcp';

    private const string TITLE = 'RevenueCat';

    protected function setUp(): void
    {
        parent::setUp();

        DB::connection('intelligence')->table('nervous_system_tools')->where('name', self::TITLE)->delete();
        DB::connection('workflow')->table('integrations')->where('name', self::SLUG)->delete();
    }

    public function testUpSeedsTheServerAndItsCatalogRow(): void
    {
        $this->seedRevenueCat();

        $integration = $this->integration();
        $tool = $this->tool();

        $this->assertSame('mcp', $integration->type);
        $this->assertSame($integration->getId(), $tool->integrations_id);
        $this->assertSame(ToolTypeEnum::MCP->value, $tool->tool_type);
        $this->assertSame(['neuron'], $tool->frameworks);
        $this->assertSame(1, (int) $tool->is_active);
    }

    public function testTheCatalogRowIsFiledUnderFinanceAndBilling(): void
    {
        $this->seedRevenueCat();

        $categoryId = DB::connection('intelligence')->table('nervous_system_tool_categories')
            ->where('apps_id', 0)
            ->where('slug', 'finance-billing')
            ->value('id');

        $this->assertNotNull($categoryId);
        $this->assertSame((int) $categoryId, (int) $this->tool()->tool_category_id);
    }

    public function testRunningUpTwiceSeedsEachRowOnce(): void
    {
        $this->seedRevenueCat();
        $this->seedRevenueCat();

        $this->assertSame(1, DB::connection('workflow')->table('integrations')->where('name', self::SLUG)->count());
        $this->assertSame(1, DB::connection('intelligence')->table('nervous_system_tools')->where('name', self::TITLE)->count());
    }

    public function testTheCatalogRowIsNotSeededWithoutTheServerItPointsAt(): void
    {
        $this->migration(self::TOOL_MIGRATION)->up();

        $this->assertSame(0, DB::connection('intelligence')->table('nervous_system_tools')->where('name', self::TITLE)->count());
    }

    public function testDownRemovesBothRows(): void
    {
        $this->seedRevenueCat();

        $this->migration(self::TOOL_MIGRATION)->down();
        $this->migration(self::INTEGRATION_MIGRATION)->down();

        $this->assertSame(0, DB::connection('intelligence')->table('nervous_system_tools')->where('name', self::TITLE)->count());
        $this->assertSame(0, DB::connection('workflow')->table('integrations')->where('name', self::SLUG)->count());
    }

    public function testTheServerTakesAKeyAndOffersNoOAuth(): void
    {
        $this->seedRevenueCat();

        $config = McpServerConfig::fromIntegration($this->integration());

        $this->assertSame('https://mcp.revenuecat.ai/mcp', $config->url);
        $this->assertFalse($config->urlPerConnection);
        $this->assertSame('revenuecat', $config->prefix);
        $this->assertNull($config->authHeader);
        $this->assertNull($config->authQueryParam);
        $this->assertSame(30000, $config->timeoutMs);
        $this->assertTrue($config->supports(McpAuthEnum::BEARER));
        $this->assertFalse($config->supports(McpAuthEnum::OAUTH));
        $this->assertFalse($config->supports(McpAuthEnum::NONE));
        $this->assertSame([], $config->asyncJobs);
    }

    public function testAccountSignInSettingsAndUnpreviewedStoreWritesAreDenied(): void
    {
        $this->seedRevenueCat();

        $config = McpServerConfig::fromIntegration($this->integration());

        foreach ([
            'create-iam-authentication-method',
            'update-iam-authentication-method',
            'delete-iam-authentication-method',
            'update-iam-settings',
            'update-iam-attribute-permissions',
            'set-product-store-state',
            'upload-product-store-state-screenshot',
            'submit-product-feedback',
        ] as $tool) {
            $this->assertTrue($config->isExcluded($tool), $tool);
        }
    }

    public function testReportingCatalogAndReviewablePlansStayAvailable(): void
    {
        $this->seedRevenueCat();

        $config = McpServerConfig::fromIntegration($this->integration());

        foreach ([
            'get-overview-metrics',
            'get-chart-data',
            'get-customer',
            'list-subscriptions',
            'create-project',
            'create-webhook-integration',
            'create-product-store-state-plan',
            'plan-product-store-state-plan',
            'get-product-store-state-plan',
            'apply-product-store-state-plan',
            'get-iam-settings',
        ] as $tool) {
            $this->assertFalse($config->isExcluded($tool), $tool);
        }
    }

    public function testAnAgentConnectsWithAPastedKey(): void
    {
        $this->seedRevenueCat();
        $agent = $this->makeAgent();

        $this->assertSame(2, $this->connectAgent($agent, $this->tool(), token: 'sk_revenuecat_key'));

        $credentials = $this->credentials($agent, $this->integration());
        $this->assertSame('sk_revenuecat_key', $credentials->rawToken());
        $this->assertFalse($credentials->isOAuthGrant());
    }

    private function seedRevenueCat(): void
    {
        $this->migration(self::INTEGRATION_MIGRATION)->up();
        $this->migration(self::TOOL_MIGRATION)->up();
    }

    private function migration(string $name): Migration
    {
        return require database_path('migrations/' . $name . '.php');
    }

    private function integration(): Integrations
    {
        return Integrations::query()->where('name', self::SLUG)->where('apps_id', 0)->firstOrFail();
    }

    private function tool(): Tool
    {
        return Tool::query()->where('name', self::TITLE)->where('apps_id', 0)->firstOrFail();
    }
}
