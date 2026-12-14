<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Imports;

use Baka\Support\Str;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use Kanvas\Apps\Models\Apps;
use Kanvas\Filesystem\Models\FilesystemMapper;
use Kanvas\Imports\Actions\CreateMapperFromTemplateAction;
use Kanvas\Imports\Actions\RepointTemplateMappersAction;
use Kanvas\Imports\DataTransferObject\ImportTemplate;
use Kanvas\Imports\DataTransferObject\MapperFromTemplate;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use PHPUnit\Framework\Attributes\Group;
use Tests\Ecosystem\Integration\Imports\Concerns\CreatesImportSources;
use Tests\TestCase;

/**
 * Serial: the repoint sweeps every mapper in the database, so it locks rows other processes write.
 */
#[Group('serial')]
final class TemplateMapperModuleTest extends TestCase
{
    use CreatesImportSources;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem', 'inventory'];

    public function testANewTemplateMapperUsesTheAppWideImportableModule(): void
    {
        $mapper = $this->createFrom($this->template());

        $this->assertSame(
            SystemModulesRepository::findImportable(Products::class)->getId(),
            (int) $mapper->system_modules_id
        );
    }

    public function testAMapperMadeOnTheAppsOwnModuleIsReusedNotDuplicated(): void
    {
        $template = $this->template();
        $old = $this->mapperOnTheAppsOwnModule($template);

        $mapper = $this->createFrom($template);

        $this->assertSame($old->getId(), $mapper->getId());
    }

    public function testAModelWithNoImportableAppWideModuleKeepsTheAppsOwn(): void
    {
        $modelName = 'Tests\\NotImportable\\Model' . Str::random(10);

        $mapper = $this->createFrom($this->template(systemModule: $modelName));

        $this->assertSame(app(Apps::class)->getId(), (int) $mapper->systemModule->apps_id);
        $this->assertSame($modelName, $mapper->systemModule->model_name);
    }

    public function testTheRepointListsFirstAndMovesOnlyWithApply(): void
    {
        $template = $this->template();
        $old = $this->mapperOnTheAppsOwnModule($template);
        $untouched = $this->mapperOnTheAppsOwnModule($template, configuration: []);
        $appWide = SystemModulesRepository::findImportable(Products::class)->getId();
        $ownModule = (int) $old->system_modules_id;

        $listed = new RepointTemplateMappersAction()->execute();

        $this->assertContains($old->getId(), array_column($listed, 'mapper_id'));
        $this->assertNotContains($untouched->getId(), array_column($listed, 'mapper_id'));
        $this->assertSame($ownModule, (int) $old->refresh()->system_modules_id);

        new RepointTemplateMappersAction(apply: true)->execute();

        $this->assertSame($appWide, (int) $old->refresh()->system_modules_id);
        $this->assertSame($ownModule, (int) $untouched->refresh()->system_modules_id);
    }

    private function template(?string $systemModule = null): ImportTemplate
    {
        $definition = File::json(resource_path('import-templates/dealer-vehicle-csv.json'));
        $definition['key'] = 'test-template-' . Str::random(10);
        $definition['name'] = 'Test template ' . Str::random(10);
        $definition['product_type'] = null;
        $definition['system_module'] = $systemModule ?? Products::class;

        return ImportTemplate::fromDefinition($definition);
    }

    private function createFrom(ImportTemplate $template): FilesystemMapper
    {
        return new CreateMapperFromTemplateAction(
            new MapperFromTemplate(
                template: $template,
                app: app(Apps::class),
                branch: $this->importUser()->getCurrentBranch(),
                user: $this->importUser(),
            )
        )->execute();
    }

    private function mapperOnTheAppsOwnModule(ImportTemplate $template, ?array $configuration = null): FilesystemMapper
    {
        $app = app(Apps::class);
        $user = $this->importUser();
        $options = $template->resolveOptions([]);

        return FilesystemMapper::create([
            'apps_id' => $app->getId(),
            'users_id' => $user->getId(),
            'companies_id' => $user->getCurrentCompany()->getId(),
            'companies_branches_id' => $user->getCurrentBranch()->getId(),
            'system_modules_id' => SystemModulesRepository::getByModelName(Products::class, $app)->getId(),
            'name' => 'Old mapper ' . Str::random(10),
            'file_header' => $template->fileHeader,
            'mapping' => $template->mappingFor($options),
            'configuration' => $configuration ?? [
                'template' => ['key' => $template->key, 'signature' => $template->signature($options)],
            ],
        ]);
    }
}
