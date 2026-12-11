<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Imports;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Kanvas\Filesystem\Enums\FilesystemImportOriginEnum;
use Kanvas\Filesystem\Models\FilesystemImports;
use Kanvas\Imports\Actions\RunImportSourceAction;
use Kanvas\Imports\DataTransferObject\ImportRunResult;
use Kanvas\Imports\Enums\ImportRunStatusEnum;
use Kanvas\Imports\Enums\ImportRunTriggerEnum;
use Kanvas\Imports\Jobs\RunImportSourceJob;
use Kanvas\Imports\Models\ImportSource;
use Kanvas\Imports\Models\ImportSourceRun;
use RuntimeException;
use Tests\Ecosystem\Integration\Imports\Concerns\CreatesImportSources;
use Tests\Ecosystem\Integration\Imports\Fakes\FakeRemoteFileClient;
use Tests\Ecosystem\Integration\Imports\Fakes\FakeRemoteFileClientFactory;
use Tests\TestCase;

final class ImportSourceRunTest extends TestCase
{
    use CreatesImportSources;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem', 'inventory'];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function testACompletedRunIsRecordedWithTheImportItQueued(): void
    {
        $source = $this->makeSource([['pattern' => 'MP10425.csv']], unpublishMissing: false);
        $client = new FakeRemoteFileClient([
            'MP10425.csv' => $this->dealerCsv(
                ['VIN-A', 'S1', 'New', '2026', 'Cadillac', 'XT6', '', '62000', '59900', ''],
                ['VIN-B', 'S2', 'Used', '2020', 'Honda', 'Civic', '', '', '18500', ''],
            ),
        ]);

        $result = $this->runWith($source, $client);

        $run = $this->onlyRun($source);
        $this->assertSame(ImportRunStatusEnum::COMPLETED, $run->status, (string) $run->message);
        $this->assertSame(ImportRunTriggerEnum::SCHEDULE, $run->trigger);
        $this->assertSame(2, $run->rows);
        $this->assertSame('MP10425.csv', $run->files[0]['matched']);
        $this->assertNull($run->unpublished_count);
        $this->assertNotNull($run->started_at);
        $this->assertNotNull($run->finished_at);
        $this->assertSame($result->filesystemImport->getId(), (int) $run->filesystem_imports_id);

        $import = FilesystemImports::find($result->filesystemImport->getId());
        $this->assertSame(FilesystemImportOriginEnum::SCHEDULED, $import->origin);
        $this->assertSame($source->getId(), (int) $import->import_sources_id);
    }

    public function testASkippedRunStaysVisibleWithNoImport(): void
    {
        $source = $this->makeSource([['pattern' => 'MP10425.csv'], ['pattern' => 'MP24456.csv']]);
        $client = new FakeRemoteFileClient([
            'MP10425.csv' => $this->dealerCsv(['VIN-A', 'S1', 'New', '2026', 'Cadillac', 'XT6', '', '62000', '', '']),
        ]);

        $this->runWith($source, $client);

        $run = $this->onlyRun($source);
        $this->assertSame(ImportRunStatusEnum::SKIPPED, $run->status);
        $this->assertSame('Required file MP24456.csv is missing', $run->message);
        $this->assertNull($run->filesystem_imports_id);
        $this->assertFalse($run->files[1]['downloaded']);
    }

    public function testAFailedRunKeepsTheError(): void
    {
        $source = $this->makeSource([['pattern' => 'MP10425.csv']]);

        try {
            $this->runWith($source, new FakeRemoteFileClient([], failOnList: true));
            $this->fail('The listing error should reach the job.');
        } catch (RuntimeException) {
        }

        $run = $this->onlyRun($source);
        $this->assertSame(ImportRunStatusEnum::FAILED, $run->status);
        $this->assertSame('Connection reset by peer', $run->message);
        $this->assertNotNull($run->finished_at);
    }

    public function testADryRunRecordsNoRun(): void
    {
        $source = $this->makeSource([['pattern' => 'MP10425.csv']]);
        $client = new FakeRemoteFileClient([
            'MP10425.csv' => $this->dealerCsv(['VIN-A', 'S1', 'New', '2026', 'Cadillac', 'XT6', '', '62000', '', '']),
        ]);

        new RunImportSourceAction(
            source: $source,
            dryRun: true,
            clients: new FakeRemoteFileClientFactory($client),
        )->execute();

        $this->assertSame(0, $source->runs()->count());
    }

    public function testRunNowRecordsWhoAskedAndTheScheduleRecordsNoOne(): void
    {
        $source = $this->makeSource([['pattern' => 'MP10425.csv']]);

        $manual = $source->queueRun($this->importUser());
        $scheduled = $source->queueRun();

        $this->assertSame(ImportRunStatusEnum::QUEUED, $manual->status);
        $this->assertSame(ImportRunTriggerEnum::MANUAL, $manual->trigger);
        $this->assertSame($this->importUser()->getId(), (int) $manual->users_id);
        $this->assertSame([], $manual->files);
        $this->assertSame(ImportRunTriggerEnum::SCHEDULE, $scheduled->trigger);
        $this->assertNull($scheduled->users_id);
        Queue::assertPushed(RunImportSourceJob::class, fn (RunImportSourceJob $job) => $job->run?->is($manual) === true);
    }

    public function testTheJobFailsARunTheWorkerNeverFinished(): void
    {
        $source = $this->makeSource([['pattern' => 'MP10425.csv']]);
        $running = $source->queueRun();
        $running->start();
        $finished = $source->queueRun();
        $finished->finish(new ImportRunResult(ImportRunStatusEnum::SKIPPED, 'Nothing new'));

        new RunImportSourceJob($source, $running)->failed(new RuntimeException('Job timed out'));
        new RunImportSourceJob($source, $finished)->failed(new RuntimeException('Job timed out'));

        $this->assertSame(ImportRunStatusEnum::FAILED, $running->refresh()->status);
        $this->assertSame('Job timed out', $running->message);
        $this->assertSame(ImportRunStatusEnum::SKIPPED, $finished->refresh()->status);
    }

    private function onlyRun(ImportSource $source): ImportSourceRun
    {
        $runs = $source->runs()->get();
        $this->assertCount(1, $runs);

        return $runs->first();
    }

    private function runWith(ImportSource $source, FakeRemoteFileClient $client): ImportRunResult
    {
        return new RunImportSourceAction(
            source: $source,
            clients: new FakeRemoteFileClientFactory($client),
            filesystemService: $this->fakeUploads(),
        )->execute();
    }
}
