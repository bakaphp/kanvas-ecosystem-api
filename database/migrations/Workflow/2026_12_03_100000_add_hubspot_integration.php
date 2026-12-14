<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Registers the HubSpot CRM connection. It is OAuth: saving it asks for no fields and returns the
 * `oauth_url` that opens HubSpot's consent screen (HubSpotHandler). Unrelated to `hubspot_mcp`,
 * the agent tool.
 */
return new class () extends Migration {
    protected $connection = 'workflow';

    public function up(): void
    {
        $exists = DB::connection('workflow')->table('integrations')
            ->where('name', 'hubspot')
            ->where('apps_id', 0)
            ->exists();

        if ($exists) {
            return;
        }

        DB::connection('workflow')->table('integrations')->insert([
            'uuid' => (string) Str::uuid(),
            'name' => 'hubspot',
            'handler' => 'Kanvas\\Connectors\\HubSpot\\Handlers\\HubSpotHandler',
            'apps_id' => 0,
            'config' => json_encode([
                'redirect_url' => ['type' => 'text', 'required' => false],
            ]),
            'type' => 'oauth',
            'is_deleted' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::connection('workflow')->table('integrations')
            ->where('name', 'hubspot')
            ->where('apps_id', 0)
            ->delete();
    }
};
