<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kanvas\NervousSystem\Capability\Enums\ToolTypeEnum;

return new class () extends Migration {
    private const string SLUG = 'zernio_mcp';

    private const string TITLE = 'Zernio';

    private const string CATEGORY = 'marketing-analytics';

    private const string DESCRIPTION = 'Zernio over MCP: the connected workspace\'s posts, accounts, analytics, ads, '
        . 'messaging, automations, commerce, calendar, files, campaigns, money and contacts. Find the operation '
        . 'first (search_operations), read its inputs, then run it with call_operation — the 26 pinned tools '
        . '(list_posts, create_post, ...) follow the same v2 operation ids. Reports, listings and lookups run '
        . 'freely. This connection can create and schedule posts, manage accounts, send messages, run '
        . 'automations and write calendar/file entries — state exactly what it will change before doing it. '
        . 'It CANNOT spend ad budget, place a commerce order, move money, or write campaigns or analytics: '
        . 'those scopes are not granted. If asked to do any of those, say so plainly and point the person to '
        . 'their Zernio dashboard instead of attempting it or pretending it happened. A publish with '
        . '`publishNow: true` runs as a background job; check it with get_job rather than assuming it is done. '
        . 'Responses longer than 80,000 characters come back truncated (`_truncated: true`) — say so if it '
        . 'happens. Connect it with the Connect button, or paste an API key from the workspace\'s API keys page.';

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
