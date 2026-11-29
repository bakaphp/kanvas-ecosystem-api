<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Merges into the existing config instead of replacing it: the stripe row's fields were set by hand per
 * environment and are not in the repo. A row seeded with no config gets the fields StripeHandler reads,
 * or the setup form would offer only this one.
 */
return new class () extends Migration {
    protected $connection = 'workflow';

    private const string FIELD = 'invoice_receipts';

    private const array HANDLER_FIELDS = [
        'stripe_secret_key' => ['type' => 'password', 'required' => true],
        'stripe_publishable_key' => ['type' => 'text', 'required' => false],
        'stripe_webhook_secret' => ['type' => 'password', 'required' => false],
    ];

    public function up(): void
    {
        $this->updateConfig(fn (array $config): array => [
            ...self::HANDLER_FIELDS,
            ...$config,
            self::FIELD => ['type' => 'text', 'required' => false],
        ]);
    }

    public function down(): void
    {
        $this->updateConfig(function (array $config): array {
            unset($config[self::FIELD]);

            return $config;
        });
    }

    private function updateConfig(callable $change): void
    {
        $query = DB::connection('workflow')->table('integrations')
            ->where('name', 'stripe')
            ->where('apps_id', 0);

        $row = $query->first();

        if ($row === null) {
            return;
        }

        $query->update([
            'config' => json_encode($change(json_decode((string) $row->config, true) ?: [])),
            'updated_at' => now(),
        ]);
    }
};
