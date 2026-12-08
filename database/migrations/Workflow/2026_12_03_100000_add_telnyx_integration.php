<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The row the shared `integrationCompany` mutation resolves Telnyx's handler from. The public key is
 * asked for because Telnyx signs its webhooks with the account's Ed25519 key and nothing else.
 */
return new class () extends Migration {
    protected $connection = 'workflow';

    public function up(): void
    {
        if (DB::connection('workflow')->table('integrations')->where('name', 'telnyx')->where('apps_id', 0)->exists()) {
            return;
        }

        $config = [
            'api_key' => ['type' => 'password', 'required' => true],
            'public_key' => ['type' => 'text', 'required' => true],
            'from_number' => ['type' => 'text', 'required' => false],
        ];

        DB::connection('workflow')->table('integrations')->insert([
            'uuid' => (string) Str::uuid(),
            'name' => 'telnyx',
            'handler' => 'Kanvas\\Connectors\\Telnyx\\Handlers\\TelnyxHandler',
            'apps_id' => 0,
            'config' => json_encode($config),
            'type' => 'key',
            'is_deleted' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::connection('workflow')->table('integrations')
            ->where('name', 'telnyx')
            ->where('apps_id', 0)
            ->delete();
    }
};
