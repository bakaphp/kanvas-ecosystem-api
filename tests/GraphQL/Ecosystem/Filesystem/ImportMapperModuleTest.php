<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem\Filesystem;

use Baka\Support\Str;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\SystemModules\Actions\EnableImportModuleAction;
use Kanvas\SystemModules\Models\SystemModules;
use Tests\TestCase;

final class ImportMapperModuleTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem'];

    private const array FIELDS = [
        'product_name' => ['required' => true],
        'sku' => ['required' => true],
        'quantity' => ['required' => false],
    ];

    public function testTheMapperDialogListsProducts(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ '
            query {
                globalSystemModels(first: 100, where: { column: USE_IMPORT, operator: EQ, value: 1 }) {
                    data { id name fields }
                }
            }
        ');

        $response->assertSuccessful();
        $names = array_column($response->json('data.globalSystemModels.data'), 'name');
        $this->assertContains('Products', $names);
    }

    public function testCreatesAMapperOnAnImportableAppWideModule(): void
    {
        $module = $this->importableModule();

        $response = $this->createImportMapper($module->getId(), ['product_name' => 'Title', 'sku' => 'SKU']);

        $response->assertJsonMissingPath('errors');
        $this->assertSame('Feed mapper', $response->json('data.createImportMapper.name'));
    }

    public function testRefusesAnAppWideModuleThatIsNotImportable(): void
    {
        $module = SystemModules::create([
            'model_name' => 'Tests\\NotImportable\\Model' . Str::random(10),
            'apps_id' => 0,
            'name' => 'Not importable',
            'use_import' => 0,
        ]);

        $response = $this->createImportMapper($module->getId(), ['product_name' => 'Title', 'sku' => 'SKU']);

        $this->assertSame('This entity cannot be imported into.', $response->json('errors.0.message'));
    }

    public function testRefusesAnotherAppsModule(): void
    {
        $module = SystemModules::create([
            'model_name' => 'Tests\\OtherApp\\Model' . Str::random(10),
            'apps_id' => app(Apps::class)->getId() + 100000,
            'name' => 'Other app',
            'use_import' => 1,
        ]);

        $response = $this->createImportMapper($module->getId(), ['product_name' => 'Title', 'sku' => 'SKU']);

        $this->assertSame('This entity cannot be imported into.', $response->json('errors.0.message'));
    }

    public function testRequiresTheModulesRequiredFields(): void
    {
        $module = $this->importableModule();

        $response = $this->createImportMapper($module->getId(), ['product_name' => 'Title']);

        $this->assertStringContainsString('sku', (string) $response->json('errors.0.extensions.validation.fields.0'));
    }

    private function importableModule(): SystemModules
    {
        return new EnableImportModuleAction(
            modelName: 'Tests\\Importable\\Model' . Str::random(10),
            name: 'Importable',
            fields: self::FIELDS,
        )->execute();
    }

    private function createImportMapper(int $systemModuleId, array $mapping): TestResponse
    {
        return $this->graphQL(
            /** @lang GraphQL */
            '
            mutation($input: FilesystemMapperInput!) {
                createImportMapper(input: $input) { id name }
            }',
            [
                'input' => [
                    'name' => 'Feed mapper',
                    'system_module_id' => $systemModuleId,
                    'file_header' => ['Title', 'SKU'],
                    'mapping' => $mapping,
                ],
            ]
        );
    }
}
