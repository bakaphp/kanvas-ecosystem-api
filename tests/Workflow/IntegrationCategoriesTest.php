<?php

declare(strict_types=1);

namespace Tests\Workflow;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class IntegrationCategoriesTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'intelligence'];

    public function testEveryGlobalIntegrationHasAGlobalCategory(): void
    {
        $integrations = DB::connection('workflow')->table('integrations')
            ->where('apps_id', 0)
            ->where('is_deleted', 0)
            ->get(['name', 'tool_category_id']);

        $this->assertNotEmpty($integrations);
        $this->assertSame(
            [],
            $integrations->whereNull('tool_category_id')->pluck('name')->all(),
            'Every global integration platform must be assigned a category.',
        );

        $categoryIds = $integrations->pluck('tool_category_id')->unique()->values();
        $globalCategoryIds = DB::connection('intelligence')->table('nervous_system_tool_categories')
            ->where('apps_id', 0)
            ->whereIn('id', $categoryIds)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $this->assertEqualsCanonicalizing($categoryIds->map(fn ($id): int => (int) $id)->all(), $globalCategoryIds);
    }
}
