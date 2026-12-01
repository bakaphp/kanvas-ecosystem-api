<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kanvas\NervousSystem\Capability\Enums\ToolTypeEnum;

/**
 * Filed under `finance-billing` beside Stripe: it is where an app's subscription revenue lives.
 */
return new class () extends Migration {
    private const string SLUG = 'revenuecat_mcp';

    private const string TITLE = 'RevenueCat';

    private const string CATEGORY = 'finance-billing';

    private const string DESCRIPTION = 'RevenueCat over MCP — read an app\'s subscription business: revenue, MRR, active '
        . 'subscriptions and trials, trial conversion, churn, refunds and the other charts; look up a customer and '
        . 'what they are subscribed to; and read or set up a project\'s catalog: apps, products, entitlements, '
        . 'offerings, packages, paywalls, experiments and webhooks. It can also create or reprice products on the App '
        . 'Store and Google Play through a plan: create the plan, run planning, read the differences and warnings '
        . 'back to the person, and apply it only after they say yes; never apply a plan that carries a blocker. '
        . 'Get the same explicit yes before submitting products to a store, changing a price, granting a customer an '
        . 'entitlement, or archiving or deleting anything, and say exactly what will change first. Planning and '
        . 'applying run in the background: check the plan a few times, then report where it stands and end your '
        . 'turn rather than checking in a loop. Report the numbers the tools returned; never invent a metric, a '
        . 'customer or a subscription they did not. Connect it by pasting a RevenueCat API v2 secret key (Project '
        . 'settings, API keys). The key decides what you may do: a read-only key is enough for reporting.';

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
