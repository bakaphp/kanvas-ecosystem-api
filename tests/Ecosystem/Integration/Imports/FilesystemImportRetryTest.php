<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Imports;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Actions\DispatchFilesystemImportAction;
use Kanvas\Filesystem\Actions\RetryFilesystemImportAction;
use Kanvas\Filesystem\Jobs\RetryFilesystemImportJob;
use Kanvas\Filesystem\Models\FilesystemImports;
use Kanvas\Filesystem\Models\FilesystemMapper;
use Kanvas\Inventory\Importer\Jobs\ProductImporterJob;
use Kanvas\SystemModules\Models\SystemModules;
use RuntimeException;
use Tests\Ecosystem\Integration\Imports\Concerns\CreatesImportSources;
use Tests\Ecosystem\Integration\Imports\Fakes\FailingImportModel;
use Tests\TestCase;

final class FilesystemImportRetryTest extends TestCase
{
    use CreatesImportSources;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem', 'inventory'];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function testAFailedImportIsQueuedAgainWithItsErrorsCleared(): void
    {
        $import = $this->makeImport(['status' => 'failed', 'exception' => ['message' => 'Worker timed out']]);

        new RetryFilesystemImportAction($import)->execute();

        $import->refresh();
        $this->assertSame('pending', $import->status);
        $this->assertNull($import->exception);
        $this->assertNull($import->finished_at);
        Queue::assertPushed(
            RetryFilesystemImportJob::class,
            fn (RetryFilesystemImportJob $job) => $job->filesystemImport->is($import)
        );
    }

    public function testAnImportStuckForMoreThanTwoHoursCanBeRetried(): void
    {
        $stuck = $this->importLastTouched('processing', hoursAgo: 3);
        $running = $this->importLastTouched('processing', hoursAgo: 1);

        $this->assertTrue($stuck->isRetryable());
        $this->assertFalse($running->isRetryable());

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Only a failed import, or one stuck for more than 2 hours, can be retried.');
        new RetryFilesystemImportAction($running)->execute();
    }

    public function testACompletedImportIsNotRetried(): void
    {
        $import = $this->makeImport(['status' => 'completed']);

        $this->expectException(ValidationException::class);
        new RetryFilesystemImportAction($import)->execute();
    }

    public function testAnApiImportIsResentNotRetried(): void
    {
        $import = $this->makeImport(['status' => 'failed', 'filesystem_mapper_id' => null]);

        $this->assertFalse($import->isRetryable());
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('An import sent through the API is retried by sending it again.');
        new RetryFilesystemImportAction($import)->execute();
    }

    public function testTheImporterJobMarksItsImportFailedWhenItDies(): void
    {
        $import = $this->makeImport(['status' => 'processing']);

        $this->importerJob($import)->failed(new RuntimeException('Worker timed out'));

        $import->refresh();
        $this->assertSame('failed', $import->status);
        $this->assertSame(['message' => 'Worker timed out'], $import->exception);
        $this->assertNotNull($import->finished_at);
    }

    public function testAnErrorAfterTheRowsAreInLeavesTheImportCompleted(): void
    {
        $errors = [['sku' => 'A', 'message' => 'Missing price']];
        $import = $this->makeImport(['status' => 'completed', 'exception' => $errors]);

        $this->importerJob($import)->failed(new RuntimeException('The notification could not be sent'));

        $import->refresh();
        $this->assertSame('completed', $import->status);
        $this->assertSame($errors, $import->exception);
    }

    public function testAHandlerThatThrowsBeforeQueueingMarksTheImportFailed(): void
    {
        $mapper = $this->mapperFor(FailingImportModel::class);
        $import = $this->makeImport(['filesystem_mapper_id' => $mapper->getId()]);

        try {
            new DispatchFilesystemImportAction($import)->execute();
            $this->fail('The handler error should reach the queue worker.');
        } catch (RuntimeException) {
        }

        $this->assertSame('failed', $import->refresh()->status);
        $this->assertSame(['message' => 'The feed could not be read'], $import->exception);
    }

    public function testTheSummaryAndErrorCountReadTheStoredResults(): void
    {
        $finished = $this->makeImport([
            'status' => 'completed',
            'results' => [
                'summary' => ['total_items' => 5, 'total_process_successfully' => 3, 'total_process_failed' => 2],
            ],
            'exception' => [['sku' => 'A'], ['sku' => 'B']],
        ]);
        $failed = $this->makeImport(['status' => 'failed', 'exception' => ['message' => 'Worker timed out']]);
        $pending = $this->makeImport();

        $this->assertSame(['total_items' => 5, 'succeeded' => 3, 'failed' => 2], $finished->summary());
        $this->assertSame(2, $finished->errorsCount());
        $this->assertSame(1, $failed->errorsCount());
        $this->assertNull($pending->summary());
        $this->assertSame(0, $pending->errorsCount());
    }

    private function importerJob(FilesystemImports $import): ProductImporterJob
    {
        return new ProductImporterJob(
            $import->uuid,
            [],
            $import->companiesBranches,
            $import->user,
            $import->regions,
            app(Apps::class),
            $import,
        );
    }

    private function importLastTouched(string $status, int $hoursAgo): FilesystemImports
    {
        $import = $this->makeImport(['status' => $status]);
        $import->forceFill(['updated_at' => now()->subHours($hoursAgo)])->save();

        return $import->refresh();
    }

    private function mapperFor(string $modelName): FilesystemMapper
    {
        $app = app(Apps::class);
        $user = $this->importUser();
        $module = SystemModules::create(['model_name' => $modelName, 'apps_id' => $app->getId(), 'name' => 'Failing']);

        return FilesystemMapper::create([
            'apps_id' => $app->getId(),
            'users_id' => $user->getId(),
            'companies_id' => $user->getCurrentCompany()->getId(),
            'companies_branches_id' => $user->getCurrentBranch()->getId(),
            'system_modules_id' => $module->getId(),
            'name' => 'Failing mapper',
            'file_header' => ['Title'],
            'mapping' => ['product_name' => 'Title'],
        ]);
    }
}
