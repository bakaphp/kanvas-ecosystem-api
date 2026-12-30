<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class () extends Migration {
    protected $connection = 'workflow';

    public function up(): void
    {
        $config = json_encode([
            'client_id' => ['type' => 'text', 'required' => true],
            'client_secret' => ['type' => 'password', 'required' => true],
            'username' => ['type' => 'text', 'required' => true],
            'password' => ['type' => 'password', 'required' => true],
            'token_url' => ['type' => 'text', 'required' => false],
            'base_url' => ['type' => 'text', 'required' => false],
            'scope' => ['type' => 'text', 'required' => false],
            'services' => ['type' => 'text', 'required' => false],
        ]);

        $integrations = DB::connection('workflow')->table('integrations');

        if ($integrations->clone()->where('name', 'domex')->where('apps_id', 0)->exists()) {
            $integrations->clone()->where('name', 'domex')->where('apps_id', 0)->update([
                'config' => $config,
                'type' => 'key',
                'updated_at' => now(),
            ]);

            return;
        }

        $integrations->insert([
            'uuid' => (string) Str::uuid(),
            'name' => 'domex',
            'handler' => 'Kanvas\Connectors\Domex\Handlers\DomexHandler',
            'apps_id' => 0,
            'config' => $config,
            'type' => 'key',
            'is_deleted' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
    }
};
