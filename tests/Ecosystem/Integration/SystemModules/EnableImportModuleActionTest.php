<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\SystemModules;

use Baka\Support\Str;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Inventory\Products\Actions\ImportProductFromFilesystemAction;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\SystemModules\Actions\EnableImportModuleAction;
use Kanvas\SystemModules\Models\SystemModules;
use Tests\TestCase;

final class EnableImportModuleActionTest extends TestCase
{
    use DatabaseTransactions;

    private const array FIELDS = [
        'product_name' => ['required' => true],
        'quantity' => ['required' => false],
    ];

    public function testCreatesAnAppWideImportableModuleWhenNoneExists(): void
    {
        $modelName = 'Tests\\Importable\\Model' . Str::random(10);

        $module = new EnableImportModuleAction($modelName, 'Importable', self::FIELDS)->execute();

        $this->assertSame(0, (int) $module->apps_id);
        $this->assertSame('Importable', $module->name);
        $this->assertSame(1, (int) $module->use_import);
        $this->assertSame(self::FIELDS, $module->fresh()->fields);
    }

    public function testRepairsTheExistingAppWideRowInsteadOfAddingOne(): void
    {
        $modelName = 'Tests\\Importable\\Model' . Str::random(10);
        $existing = SystemModules::create([
            'model_name' => $modelName,
            'apps_id' => 0,
            'name' => 'old-name',
            'slug' => 'old-slug',
            'use_import' => 0,
        ]);

        new EnableImportModuleAction($modelName, 'Importable', self::FIELDS)->execute();
        $module = new EnableImportModuleAction($modelName, 'Importable', self::FIELDS)->execute();

        $this->assertSame($existing->getId(), $module->getId());
        $this->assertSame(1, SystemModules::query()->where('model_name', $modelName)->where('apps_id', 0)->count());
        $this->assertSame('old-slug', $module->slug);
        $this->assertSame(1, (int) $module->use_import);
        $this->assertSame(self::FIELDS, $module->fresh()->fields);
    }

    public function testProductsIsImportableWithTheImporterFields(): void
    {
        $products = SystemModules::query()
            ->where('model_name', Products::class)
            ->where('apps_id', 0)
            ->where('use_import', 1)
            ->notDeleted()
            ->orderBy('id')
            ->first();

        $this->assertNotNull($products, 'Run the 2026_12_10_100000_enable_products_import_module migration.');
        $this->assertSame('Products', $products->name);
        $this->assertSame(ImportProductFromFilesystemAction::MAPPER_FIELDS, $products->fields);
    }
}
