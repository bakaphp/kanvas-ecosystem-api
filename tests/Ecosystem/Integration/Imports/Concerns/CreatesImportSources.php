<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Imports\Concerns;

use Kanvas\Apps\Models\Apps;
use Kanvas\Filesystem\Enums\FilesystemImportOriginEnum;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Filesystem\Models\FilesystemImports;
use Kanvas\Filesystem\Models\FilesystemMapper;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Imports\Actions\CreateImportSourceAction;
use Kanvas\Imports\Actions\CreateMapperFromTemplateAction;
use Kanvas\Imports\Actions\RunImportSourceAction;
use Kanvas\Imports\DataTransferObject\ImportRunResult;
use Kanvas\Imports\DataTransferObject\ImportSourceData;
use Kanvas\Imports\DataTransferObject\MapperFromTemplate;
use Kanvas\Imports\Enums\ImportDriverEnum;
use Kanvas\Imports\Enums\ImportTemplateEnum;
use Kanvas\Imports\Models\ImportConnection;
use Kanvas\Imports\Models\ImportSource;
use Kanvas\Inventory\Channels\Models\Channels;
use Kanvas\Inventory\Regions\Models\Regions;
use Kanvas\Inventory\Warehouses\Models\Warehouses;
use Kanvas\Users\Models\Users;
use Mockery;
use Tests\Ecosystem\Integration\Imports\Fakes\FakeRemoteFileClient;
use Tests\Ecosystem\Integration\Imports\Fakes\FakeRemoteFileClientFactory;
use Tests\GraphQL\Inventory\Traits\InventoryCases;

trait CreatesImportSources
{
    use InventoryCases;

    protected const string DEALER_HEADER = 'VIN,Stock #,New/Used,Year,Make,Model,Series,MSRP,Price,Photo Url List';

    protected function importUser(): Users
    {
        /** @var Users $user */
        $user = auth()->user();

        return $user;
    }

    protected function makeConnection(array $overrides = []): ImportConnection
    {
        return ImportConnection::create(array_merge([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => 0,
            'users_id' => $this->importUser()->getId(),
            'name' => 'Dealer feeds FTP',
            'driver' => ImportDriverEnum::FTP,
            'host' => 'ftp.dealerfeeds.test',
            'port' => 21,
            'username' => 'feeds',
            'password' => 'secret-password',
            'default_schedule' => '0 1 * * *',
            'timezone' => 'America/New_York',
        ], $overrides));
    }

    protected function dealerMapper(): FilesystemMapper
    {
        return new CreateMapperFromTemplateAction(
            new MapperFromTemplate(
                template: ImportTemplateEnum::DEALER_VEHICLE_CSV->template(),
                app: app(Apps::class),
                branch: $this->importUser()->getCurrentBranch(),
                user: $this->importUser(),
            )
        )->execute();
    }

    /**
     * @param list<array{pattern: string, filter?: array|null, required?: bool}> $files
     */
    protected function makeSource(
        array $files,
        bool $unpublishMissing = true,
        ?ImportConnection $connection = null
    ): ImportSource {
        $app = app(Apps::class);
        $company = $this->importUser()->getCurrentCompany();
        $this->setupInventory($app, $company, $this->importUser());

        return new CreateImportSourceAction(
            new ImportSourceData(
                app: $app,
                branch: $this->importUser()->getCurrentBranch(),
                user: $this->importUser(),
                region: Regions::fromApp($app)->fromCompany($company)->firstOrFail(),
                mapper: $this->dealerMapper(),
                connection: $connection ?? $this->makeConnection(),
                name: 'Test rooftop nightly',
                files: $files,
                warehouse: Warehouses::fromApp($app)->fromCompany($company)->firstOrFail(),
                channel: Channels::fromApp($app)->fromCompany($company)->firstOrFail(),
                unpublishMissing: $unpublishMissing,
            )
        )->execute();
    }

    protected function dealerCsv(array ...$rows): string
    {
        $lines = [self::DEALER_HEADER];
        foreach ($rows as $row) {
            $lines[] = implode(',', $row);
        }

        return implode("\n", $lines) . "\n";
    }

    protected function runWith(ImportSource $source, FakeRemoteFileClient $client): ImportRunResult
    {
        return new RunImportSourceAction(
            source: $source,
            clients: new FakeRemoteFileClientFactory($client),
            filesystemService: $this->fakeUploads(),
        )->execute();
    }

    protected function fakeUploads(): FilesystemServices
    {
        $service = Mockery::mock(FilesystemServices::class);
        $service->shouldReceive('upload')->andReturn($this->makeFilesystem());

        return $service;
    }

    protected function makeFilesystem(): Filesystem
    {
        $user = $this->importUser();
        $filesystem = new Filesystem([
            'users_id' => $user->getId(),
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $user->getCurrentCompany()->getId(),
            'name' => 'merged.csv',
            'path' => '/test/imports/merged.csv',
            'url' => 'https://example.test/merged.csv',
            'size' => '10',
            'file_type' => 'csv',
        ]);
        $filesystem->save();

        return $filesystem;
    }

    /**
     * Fake the queue first: creating the row fires the queued observer that starts the importer.
     */
    protected function makeImport(array $attributes = []): FilesystemImports
    {
        $app = app(Apps::class);
        $user = $this->importUser();
        $company = $user->getCurrentCompany();
        $this->setupInventory($app, $company, $user);

        return FilesystemImports::create(array_merge([
            'apps_id' => $app->getId(),
            'users_id' => $user->getId(),
            'companies_id' => $company->getId(),
            'companies_branches_id' => $user->getCurrentBranch()->getId(),
            'regions_id' => Regions::fromApp($app)->fromCompany($company)->firstOrFail()->getId(),
            'filesystem_id' => $this->makeFilesystem()->getId(),
            'filesystem_mapper_id' => $this->dealerMapper()->getId(),
            'status' => 'pending',
            'origin' => FilesystemImportOriginEnum::UPLOAD,
        ], $attributes));
    }
}
