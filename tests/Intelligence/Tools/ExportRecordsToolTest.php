<?php

declare(strict_types=1);

namespace Tests\Intelligence\Tools;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Exceptions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\CompanyScope;
use Kanvas\Connectors\Apollo\Services\CsvExportService;
use Kanvas\Intelligence\Agents\Neuron\Nodes\BoundedToolNode;
use Kanvas\Intelligence\Agents\Neuron\Tools\Common\ExportRecordsTool;
use Kanvas\Users\Models\Users;
use NeuronAI\Agent\AgentState;
use NeuronAI\Exceptions\ToolRunsExceededException;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolRegistry;
use Override;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\AssertsToolRunKeys;

final class ExportRecordsToolTest extends TestCase
{
    use AssertsToolRunKeys;
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'crm', 'ecosystem'];

    private ExportRecordsTool $tool;
    private Companies $company;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->company = static::$cachedUser->getCurrentCompany();
        $this->tool = new ExportRecordsTool()->withContext(app(Apps::class), $this->company, static::$cachedUser);
        $this->instance(CsvExportService::class, new class () extends CsvExportService {
            private int $uploads = 0;

            #[Override]
            protected function store(
                Apps $app,
                Companies $company,
                Users $user,
                string $filename,
                string $content,
            ): string {
                return 'https://fake.test/' . ++$this->uploads . '.csv';
            }
        });
    }

    public function testDistinctExportsHaveIndependentBudgetsButIdenticalCallsAreStillLimited(): void
    {
        $this->assertRunKeyFollowsInputs(clone $this->tool);
        $state = new AgentState();
        $tools = new ToolRegistry([$this->tool]);
        $node = new class () extends BoundedToolNode {
            public function check(ToolCall $call, AgentState $state, ToolRegistry $tools): void
            {
                $this->checkToolRuns($call, $state, $tools);
            }
        };

        for ($i = 1; $i <= 11; $i++) {
            $inputs = ['record_type' => 'people', 'filters' => json_encode(['tag' => "tag-$i"], JSON_THROW_ON_ERROR)];
            $node->check(ToolCall::make('export_records', "call-$i", $inputs), $state, $tools);
        }

        for ($i = 2; $i <= 10; $i++) {
            $node->check(ToolCall::make('export_records', "repeat-$i", $inputs), $state, $tools);
        }

        $this->expectException(ToolRunsExceededException::class);
        $node->check(ToolCall::make('export_records', 'repeat-11', $inputs), $state, $tools);
    }

    public function testEquivalentFiltersReuseTheCompletedEmptyFileAcrossClonesUntilTheNextTurn(): void
    {
        $filters = ['organization' => 'NoSuchExportOrg987654', 'people_type' => 'example'];
        $first = (clone $this->tool)('people', $filters);
        $repeat = (clone $this->tool)('people', json_encode(array_reverse($filters), JSON_THROW_ON_ERROR));

        $this->assertTrue($first['success']);
        $this->assertSame('ok', $first['outcome']);
        $this->assertStringContainsString('complete', $first['note']);
        $this->assertSame(0, $first['row_count']);
        $this->assertSame([$this->company->name], $first['companies']);
        $this->assertNull($first['expires_at']);
        $this->assertSame('noop', $repeat['outcome']);
        $this->assertTrue($repeat['repeat_call']);
        $this->assertStringContainsString('already complete', $repeat['note']);
        $this->assertSame($first['file_url'], $repeat['file_url']);
        $this->assertSame($first['row_count'], $repeat['row_count']);

        $next = new ExportRecordsTool()->withContext(app(Apps::class), $this->company, static::$cachedUser);
        $this->assertSame('https://fake.test/2.csv', $next('people', $filters)['file_url']);
    }

    public function testTenantSelectionSeparatesRunKeysAndFilesAndCannotBypassAuthorization(): void
    {
        $own = (int) $this->company->getId();
        $other = $own + 1000000;
        $app = app(Apps::class);
        $tool = (clone $this->tool)->withContext(
            $app,
            $this->company,
            static::$cachedUser,
            scope: CompanyScope::withCompanies($app, $this->company, [$other]),
        );
        $inputs = ['record_type' => 'organizations'];
        $this->assertNotSame(
            (clone $tool)->setInputs($inputs + ['tenant_company_id' => $own])->getRunKey(),
            (clone $tool)->setInputs($inputs + ['tenant_company_id' => $other])->getRunKey(),
        );

        $filters = ['search' => 'NoSuchExportOrg987654'];
        $first = (clone $tool)('organizations', $filters, $own);
        $second = (clone $tool)('organizations', $filters, $other);
        $this->assertNotSame($first['file_url'], $second['file_url']);
        $denied = ($this->tool)('organizations', $filters, $other);
        $this->assertFalse($denied['success']);
        $this->assertSame('denied', $denied['outcome']);
        $this->assertSame('error', $denied['status']);
        $this->assertArrayNotHasKey('file_url', $denied);
    }

    public function testInvalidFiltersAreNotRememberedAndCanBeCorrected(): void
    {
        foreach (['{broken', []] as $filters) {
            $failure = ($this->tool)('people_match', $filters);
            $this->assertFalse($failure['success']);
            $this->assertSame('invalid_args', $failure['outcome']);
            $this->assertStringContainsString('names is required', $failure['error']);
            $this->assertArrayNotHasKey('repeat_call', $failure);
        }

        $first = ($this->tool)('people_match', ['names' => 'Ada Example, Lee Example']);
        $reverse = ($this->tool)('people_match', ['names' => 'Lee Example, Ada Example']);
        $this->assertSame(2, $first['row_count']);
        $this->assertNotSame($first['file_url'], $reverse['file_url']);
    }

    public function testFileSourceAndColumnArePartOfTheExportIdentity(): void
    {
        $tool = new class () extends ExportRecordsTool {
            public int $reads = 0;

            #[Override]
            protected function tenantFileColumn(int $filesystemId, string $column): array
            {
                $this->reads++;

                return ['Ada Example'];
            }
        };
        $tool->withContext(app(Apps::class), $this->company, static::$cachedUser);
        $filters = ['filesystem_id' => 1, 'column' => 'name'];
        $first = $tool('people_match', $filters);
        $repeat = $tool('people_match', $filters);
        $otherFile = $tool('people_match', ['filesystem_id' => 2] + $filters);
        $otherColumn = $tool('people_match', ['column' => 'contact'] + $filters);

        $this->assertSame(3, $tool->reads);
        $this->assertSame(1, $repeat['row_count']);
        $this->assertSame($first['file_url'], $repeat['file_url']);
        $this->assertNotSame($first['file_url'], $otherFile['file_url']);
        $this->assertNotSame($first['file_url'], $otherColumn['file_url']);
    }

    public function testUploadFailureIsReportedAndNotRemembered(): void
    {
        Exceptions::fake();
        $working = app(CsvExportService::class);
        $this->mock(CsvExportService::class)->shouldReceive('export')->once()->andThrow(new RuntimeException());
        $filters = ['search' => 'NoSuchExportOrg987654'];
        $failure = ($this->tool)('organizations', $filters);

        Exceptions::assertReported(RuntimeException::class);
        $this->assertFalse($failure['success']);
        $this->assertSame('provider_error', $failure['outcome']);
        $this->assertFalse($failure['retryable']);
        $this->assertStringContainsString('Do not retry', $failure['error']);
        $this->assertArrayNotHasKey('file_url', $failure);

        $this->instance(CsvExportService::class, $working);
        $this->assertSame('ok', ($this->tool)('organizations', $filters)['outcome']);
    }
}
