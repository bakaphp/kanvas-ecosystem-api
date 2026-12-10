<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kanvas\NervousSystem\Capability\Enums\ToolTypeEnum;

return new class () extends Migration {
    private const string SLUG = 'markifact_mcp';

    private const string TITLE = 'Markifact';

    private const string CATEGORY = 'marketing-analytics';

    private const string DESCRIPTION = 'Marketing platforms through Markifact: Google Ads, Meta Ads, GA4, Search Console, '
        . 'LinkedIn, TikTok, Google Sheets and the other accounts connected in the Markifact workspace. Find the '
        . 'operation first (find_operations), read its inputs (get_operation_inputs), then run it; use '
        . 'list_connections when more than one account could match. Reports and listings run freely. A write '
        . '(run_write_operation) changes a live account: a budget, a bid, a campaign status, an ad, a sheet. State '
        . 'exactly what it will change and on which account, and get the person\'s confirmation before running it. '
        . 'Report the numbers the tools returned; never invent a metric or a result. A report that produces a file '
        . 'is shared with get_file_url. Operations count against the workspace\'s Markifact credits, and what this '
        . 'connection may touch is set on the Markifact MCP server page. Connect it with the Connect button, or '
        . 'paste the token from that page.';

    protected $connection = 'intelligence';

    public function up(): void
    {
        $integrationId = DB::connection('workflow')->table('integrations')
            ->where('name', self::SLUG)
            ->where('apps_id', 0)
            ->value('id');

        $exists = DB::connection('intelligence')->table('nervous_system_tools')
            ->where('name', self::TITLE)
            ->where('apps_id', 0)
            ->exists();

        if ($integrationId === null || $exists) {
            return;
        }

        $categoryId = DB::connection('intelligence')->table('nervous_system_tool_categories')
            ->where('apps_id', 0)
            ->where('slug', self::CATEGORY)
            ->value('id');

        DB::connection('intelligence')->table('nervous_system_tools')->insert([
            'uuid' => (string) Str::uuid(),
            'apps_id' => 0,
            'name' => self::TITLE,
            'description' => self::DESCRIPTION,
            'tool_type' => ToolTypeEnum::MCP->value,
            'tool_category_id' => $categoryId,
            'handler' => null,
            'integrations_id' => $integrationId,
            'frameworks' => json_encode(['neuron']),
            'version' => '1.0.0',
            'is_active' => 1,
            'is_deleted' => 0,
            'created_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::connection('intelligence')->table('nervous_system_tools')
            ->where('name', self::TITLE)
            ->where('tool_type', ToolTypeEnum::MCP->value)
            ->where('apps_id', 0)
            ->delete();
    }
};
