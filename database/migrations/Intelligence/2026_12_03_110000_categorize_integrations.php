<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lives under Intelligence, not Workflow, because Workflow migrations run first on a fresh database:
 * from there the categories table would not exist yet, and the MCP integration rows that Intelligence
 * migrations insert would be created after this ran.
 */
return new class () extends Migration {
    protected $connection = 'intelligence';

    private const array CATEGORIES = [
        'crm' => [
            'apollo', 'apollo_mcp', 'contact_checker', 'dealer_app_center', 'dealersocket', 'drive_centric',
            'elead', 'google_people_mcp', 'hubspot_mcp', 'intras', 'license_plate_extractor', 'offerlogix',
            'plate_recognizer', 'plusval', 'reynolds', 'salesassist',
            'salesassist_console_mcp', 'salesforce', 'salesforce_mcp', 'supercarros', 'vauto', 'vinsolution',
            'zoho', 'zoho_mcp', 'chromedata',
        ],
        'calendar' => [
            'calendly', 'gmail', 'google_calendar_mcp', 'google_gmail_mcp', 'google_workspace_mcp',
            'granola_mcp', 'microsoft', 'microsoft365_mcp', 'read_ai',
        ],
        'communication' => [
            'mailgun', 'mailgun_mcp', 'meta_whatsapp', 'respond_io', 'slack_mcp', 'teams_mcp', 'twilio',
            'voice_bridge', 'voicebridge', 'wa_sender', 'whatsapp_business_mcp', 'slack', 'slack_notifications',
        ],
        'knowledge' => [
            'docusign_mcp', 'figma_mcp', 'google_drive_mcp', 'google_sheets', 'google_sheets_mcp', 'jina',
            'jotform_mcp', 'mindee', 'ms_learn_mcp', 'notion_mcp', 'onedrive', 'supadata', 'tavily',
            'tavily_mcp', 'wordpress', 'wordpress_mcp',
        ],
        'finance-billing' => [
            '700_credit', 'acumatica', 'admcloud_mcp', 'aero_ambulancia', 'alanube', 'alegra_mcp',
            'azul', 'brex', 'cardnet', 'cardnet_ztrans', 'echo_pay', 'financial_modeling_prep',
            'financialmodelingprep', 'in_app_purchase', 'inapp_purchase', 'intellicheck', 'lendflow', 'mercury',
            'mercury_mcp', 'netsuite', 'odoo', 'odoo_mcp', 'ofac', 'payway', 'quickbooks', 'stripe',
            'stripe_mcp', 'universal_assistance', 'universal_seguros', 'humano', 'deel_mcp',
        ],
        'commerce' => [
            'bigcommerce_mcp', 'brushcrazy', 'dhl', 'esim_solution', 'esim_ventamobile', 'iplus', 'movipass',
            'nzxt', 'paso_rapido', 'product_enrichment', 'shopify', 'shopify_mcp', 'teetime', 'tookan',
            'webpos', 'yusen',
        ],
        'code' => [
            'atlassian_mcp', 'browser_use_mcp', 'browserbase_mcp', 'browserless_mcp', 'claude-agent',
            'github', 'github_mcp', 'hermes', 'internal', 'kanvas', 'kernel_mcp', 'kias_mcp', 'linear_mcp',
            'mcp', 'meta_devtools_mcp', 'mssql_mcp', 'n8n_mcp', 'openclaw', 'pidev', 'playwright_mcp',
            'pomerado_mcp', 'prompt_mine', 'sap_btp_mcp', 'sentry_mcp', 'trigger-ai', 'typesafe',
            'typesense_cloud_mcp', 'vercel_mcp', 'jira', 'trello',
        ],
        'marketing-analytics' => [
            'amplitude', 'amplitude_eu_mcp', 'amplitude_mcp', 'google_ads_mcp', 'google_analytics_admin_mcp',
            'google_analytics_mcp', 'google_keyword_planner_mcp', 'google_trends_mcp', 'higgsfield_mcp',
            'klaviyo_mcp', 'meta_ads_mcp', 'pipeboard_google_ads_mcp', 'pipeboard_meta_ads_mcp',
            'recombee', 'scrapecreators_ad_library_mcp', 'shortio', 'tiktok_ads_mcp', 'hyperframes_mcp',
        ],
    ];

    private const array MISSING_CATEGORIES = [
        'finance-billing' => [
            'name' => 'Finance & Billing',
            'description' => 'Accounting, payments, billing and financial data.',
            'display_order' => 130,
        ],
        'marketing-analytics' => [
            'name' => 'Marketing & Analytics',
            'description' => 'Marketing platforms, advertising and analytics.',
            'display_order' => 140,
        ],
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::MISSING_CATEGORIES as $slug => $category) {
            DB::connection('intelligence')->table('nervous_system_tool_categories')->insertOrIgnore([
                ...$category,
                'apps_id' => 0,
                'slug' => $slug,
                'is_active' => true,
                'is_deleted' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $categoryIds = DB::connection('intelligence')->table('nervous_system_tool_categories')
            ->where('apps_id', 0)
            ->whereIn('slug', array_keys(self::CATEGORIES))
            ->pluck('id', 'slug');

        foreach (self::CATEGORIES as $slug => $integrationNames) {
            $categoryId = $categoryIds[$slug] ?? null;
            if ($categoryId === null) {
                throw new RuntimeException('Missing global integration category: ' . $slug);
            }

            DB::connection('workflow')->table('integrations')
                ->where('apps_id', 0)
                ->whereNull('tool_category_id')
                ->whereIn('name', $integrationNames)
                ->update(['tool_category_id' => $categoryId]);
        }
    }

    public function down(): void
    {
    }
};
