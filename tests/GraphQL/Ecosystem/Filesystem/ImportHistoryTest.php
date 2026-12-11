<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem\Filesystem;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Kanvas\Filesystem\Enums\FilesystemImportOriginEnum;
use Kanvas\Imports\DataTransferObject\ImportRunResult;
use Kanvas\Imports\Enums\ImportRunStatusEnum;
use Tests\Ecosystem\Integration\Imports\Concerns\CreatesImportSources;
use Tests\TestCase;

final class ImportHistoryTest extends TestCase
{
    use CreatesImportSources;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem', 'inventory'];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function testTheHistoryShowsWhereAnImportCameFromWithoutItsResults(): void
    {
        $source = $this->makeSource([['pattern' => 'MP10425.csv']]);
        $import = $this->makeImport([
            'status' => 'completed',
            'origin' => FilesystemImportOriginEnum::SCHEDULED,
            'import_sources_id' => $source->getId(),
            'results' => [
                'summary' => ['total_items' => 4, 'total_process_successfully' => 4, 'total_process_failed' => 0],
            ],
            'finished_at' => now(),
        ]);

        $rows = $this->graphQLData($this->graphQL(/** @lang GraphQL */ '
            query($source: Mixed) {
                filesystemImportHistory(
                    where: {
                        AND: [
                            { column: ORIGIN, value: "scheduled" }
                            { column: IMPORT_SOURCES_ID, value: $source }
                        ]
                    }
                ) {
                    data {
                        id origin retryable errors_count finished_at
                        summary { total_items succeeded failed }
                        import_source { id name }
                        user { id }
                    }
                }
            }
        ', ['source' => $source->getId()]), 'filesystemImportHistory')['data'];

        $this->assertCount(1, $rows);
        $this->assertSame((string) $import->getId(), $rows[0]['id']);
        $this->assertSame('SCHEDULED', $rows[0]['origin']);
        $this->assertFalse($rows[0]['retryable']);
        $this->assertSame(['total_items' => 4, 'succeeded' => 4, 'failed' => 0], $rows[0]['summary']);
        $this->assertSame($source->name, $rows[0]['import_source']['name']);
    }

    public function testAnAdminCanRetryAFailedImport(): void
    {
        $import = $this->makeImport(['status' => 'failed', 'exception' => ['message' => 'Worker timed out']]);

        $retried = $this->graphQLData($this->graphQL(/** @lang GraphQL */ '
            mutation($id: ID!) { retryFilesystemImport(id: $id) { id status retryable errors_count } }
        ', ['id' => $import->getId()]), 'retryFilesystemImport');

        $this->assertSame('pending', $retried['status']);
        $this->assertFalse($retried['retryable']);
        $this->assertSame(0, $retried['errors_count']);
    }

    public function testRetryingACompletedImportSaysWhy(): void
    {
        $import = $this->makeImport(['status' => 'completed']);

        $response = $this->graphQL(/** @lang GraphQL */ '
            mutation($id: ID!) { retryFilesystemImport(id: $id) { id } }
        ', ['id' => $import->getId()]);

        $this->assertSame(
            'Only a failed import, or one stuck for more than 2 hours, can be retried.',
            $response->json('errors.0.message')
        );
    }

    public function testASourceListsEveryRunNewestFirst(): void
    {
        $source = $this->makeSource([['pattern' => 'MP10425.csv']]);
        $skipped = $source->queueRun();
        $skipped->finish(new ImportRunResult(
            ImportRunStatusEnum::SKIPPED,
            'Required file MP10425.csv is missing',
            [['pattern' => 'MP10425.csv', 'matched' => null, 'downloaded' => false]]
        ));
        $source->queueRun($this->importUser());

        $runs = $this->graphQLData($this->graphQL(/** @lang GraphQL */ '
            query($id: Mixed) {
                importSources(where: { column: ID, value: $id }) {
                    data {
                        runs(first: 10) {
                            data { status trigger message user { id } files { pattern downloaded } }
                        }
                    }
                }
            }
        ', ['id' => $source->getId()]), 'importSources')['data'][0]['runs']['data'];

        $this->assertSame(['QUEUED', 'SKIPPED'], array_column($runs, 'status'));
        $this->assertSame(['MANUAL', 'SCHEDULE'], array_column($runs, 'trigger'));
        $this->assertNull($runs[1]['user']);
        $this->assertSame([['pattern' => 'MP10425.csv', 'downloaded' => false]], $runs[1]['files']);

        $filtered = $this->graphQLData($this->graphQL(/** @lang GraphQL */ '
            query($id: Mixed) {
                importSourceRuns(
                    where: {
                        AND: [
                            { column: IMPORT_SOURCES_ID, value: $id }
                            { column: STATUS, value: "skipped" }
                        ]
                    }
                ) {
                    data { id message import_source { id } }
                }
            }
        ', ['id' => $source->getId()]), 'importSourceRuns')['data'];

        $this->assertCount(1, $filtered);
        $this->assertSame((string) $skipped->getId(), $filtered[0]['id']);
    }

    public function testRunsCanBeListedByDate(): void
    {
        $source = $this->makeSource([['pattern' => 'MP10425.csv']]);
        $lastWeek = $source->queueRun();
        $lastWeek->forceFill(['created_at' => now()->subDays(7)])->save();
        $today = $source->queueRun();

        $runs = $this->graphQLData($this->graphQL(/** @lang GraphQL */ '
            query($id: Mixed, $since: Mixed) {
                importSourceRuns(
                    where: {
                        AND: [
                            { column: IMPORT_SOURCES_ID, value: $id }
                            { column: CREATED_AT, operator: GTE, value: $since }
                        ]
                    }
                    orderBy: [{ column: CREATED_AT, order: DESC }]
                ) {
                    data { id }
                }
            }
        ', ['id' => $source->getId(), 'since' => now()->subDay()->toDateTimeString()]), 'importSourceRuns')['data'];

        $this->assertSame([(string) $today->getId()], array_column($runs, 'id'));
    }
}
