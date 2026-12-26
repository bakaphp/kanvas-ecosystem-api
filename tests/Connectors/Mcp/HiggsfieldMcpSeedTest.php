<?php

declare(strict_types=1);

namespace Tests\Connectors\Mcp;

use Illuminate\Database\Migrations\Migration;
use Kanvas\Connectors\Mcp\DataTransferObject\McpServerConfig;
use Override;
use PHPUnit\Framework\Attributes\Group;

/** Serial: the rows are global (`apps_id = 0`), and deleting one locks out parallel processes. */
#[Group('serial')]
final class HiggsfieldMcpSeedTest extends McpSeedTestCase
{
    protected const string INTEGRATION_MIGRATION = 'Workflow/2026_09_12_100030_add_higgsfield_mcp_integration';

    protected const string TOOL_MIGRATION = 'Intelligence/2026_09_12_100031_add_higgsfield_mcp_tool';

    protected const string SLUG = 'higgsfield_mcp';

    protected const string TITLE = 'Higgsfield';

    #[Override]
    protected function seedServer(): void
    {
        parent::seedServer();

        /** @var Migration $limits */
        $limits = require database_path('migrations/Workflow/2026_12_26_100000_follow_higgsfield_videos_and_limit_its_tools.php');
        $limits->up();
    }

    public function testAVideoIsFollowedUntilItEnds(): void
    {
        $this->seedServer();

        $video = McpServerConfig::fromIntegration($this->integration())->asyncJob('generate_video');

        $this->assertSame('job_status', $video?->statusTool);
        $this->assertSame(['jobId' => 'v-1'], $video->statusArguments('v-1'));
        $this->assertFalse($video->isDone('ip_detect'), 'Still being checked.');
        $this->assertTrue($video->isDone('ip_detected'), 'Waits for a person.');
    }

    public function testOnlyMoneyIsBlockedAndWhatReachesThePublicNeedsApproval(): void
    {
        $this->seedServer();
        $config = McpServerConfig::fromIntegration($this->integration());

        foreach (['confirm_billing_purchase', 'gpu_rent', 'apps_invoke'] as $tool) {
            $this->assertTrue($config->isExcluded($tool), $tool);
        }

        foreach (['meta_ads_write', 'tiktok_publish', 'deploy_website'] as $tool) {
            $this->assertFalse($config->isExcluded($tool), $tool);
            $this->assertContains($tool, $config->approvalRequired);
        }

        foreach (['generate_video', 'generate_image', 'estimate_video_cost', 'media_import_url', 'set_project_credit_limit'] as $tool) {
            $this->assertFalse($config->isExcluded($tool), $tool);
            $this->assertNotContains($tool, $config->approvalRequired);
        }

        $this->assertSame('https://mcp.higgsfield.ai/mcp', $config->url, 'The rest of the row is kept.');
    }
}
