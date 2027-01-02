<?php

declare(strict_types=1);

namespace Tests\ContentEngine\Integration\Reviews;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\ContentEngine\Reviews\Actions\UpsertCompanyReviewTypeAction;
use Kanvas\ContentEngine\Reviews\DataTransferObject\CompanyReviewType as CompanyReviewTypeData;
use Kanvas\ContentEngine\Reviews\Models\CompanyReviewType;
use RuntimeException;

final class CompanyReviewTypeConcurrencyTest extends ReviewTestCase
{
    // Both writers must commit independently. The prefixed tables are dropped after each test.
    protected $connectionsToTransact = [null, 'ecosystem'];

    public function testConcurrentUpsertsProduceOneActiveRecord(): void
    {
        config(['database.connections.competitor' => config('database.connections.content_engine')]);
        $first = DB::connection('content_engine');
        $this->assertNotSame($first->getPdo(), DB::connection('competitor')->getPdo());
        $first->statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        DB::connection('competitor')->statement('SET SESSION innodb_lock_wait_timeout = 2');
        $winner = null;

        // Interleave the transactions after the first missing-row read, before its INSERT.
        // READ COMMITTED avoids a gap lock, forcing the duplicate-key recovery path.
        $first->beforeExecuting(function (string $sql) use (&$winner): void {
            if ($winner === null && str_starts_with($sql, 'insert into')) {
                $data = $this->data(['link' => 'https://example.test/other', 'config' => ['keep']]);
                $data->type->setConnection('competitor');
                $winner = new UpsertCompanyReviewTypeAction($data)->execute();
            }
        });

        $result = new UpsertCompanyReviewTypeAction($this->data())->execute();
        $this->assertNotNull($winner);
        $this->assertSame($winner->id, $result->id);
        $this->assertSame(['keep'], CompanyReviewType::sole()->config);
        $this->assertSame($this->input['link'], CompanyReviewType::sole()->link);
    }

    private function data(array $changes = []): CompanyReviewTypeData
    {
        return CompanyReviewTypeData::from(
            app(Apps::class),
            auth()->user(),
            auth()->user()->getCurrentCompany(),
            $changes + $this->input
        );
    }

    public function testDatabaseRejectsDuplicateActiveRecord(): void
    {
        CompanyReviewType::create($this->input);
        $this->expectException(UniqueConstraintViolationException::class);
        CompanyReviewType::create($this->input);
    }

    public function testOptionalAttributionColumnsArePopulatedOnlyOnCreation(): void
    {
        $schema = DB::connection('content_engine')->getSchemaBuilder();
        $schema->table('companies_review_types', function (Blueprint $table): void {
            $table->unsignedBigInteger('apps_id');
            $table->unsignedBigInteger('users_id');
        });
        $action = new UpsertCompanyReviewTypeAction($this->data());
        $row = $action->execute();
        $this->assertSame(auth()->id(), $row->user->getId());
        $this->assertSame(app(Apps::class)->getId(), $row->apps_id);
        $row->users_id = $this->createUser()->getId();
        $row->saveOrFail();
        $this->assertSame($row->users_id, $action->execute()->users_id);
    }

    public function testMigrationRejectsNullableIdentity(): void
    {
        $this->migration->down();
        $schema = DB::connection('content_engine')->getSchemaBuilder();
        $schema->table('companies_review_types', function (Blueprint $table): void {
            $table->unsignedBigInteger('companies_branches_id')->nullable()->change();
        });
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Expected a non-null integer column: companies_branches_id');
        $this->migration->up();
    }

    public function testMultipleDeletedRowsCanCoexist(): void
    {
        $action = new UpsertCompanyReviewTypeAction($this->data());
        $ids = [];
        for ($i = 0; $i < 2; $i++) {
            $row = $action->execute();
            $ids[] = $row->id;
            $row->softDelete();
        }
        $this->assertNotContains($action->execute()->id, $ids);
        $this->assertSame($ids, CompanyReviewType::where('is_deleted', 1)->orderBy('id')->pluck('id')->all());
        $this->assertSame(1, CompanyReviewType::notDeleted()->count());
    }

    public function testUniqueMigrationRejectsExistingActiveDuplicates(): void
    {
        $this->migration->down();
        CompanyReviewType::create($this->input);
        CompanyReviewType::create(['config' => ['different']] + $this->input);
        $before = CompanyReviewType::orderBy('id')->get()->toArray();

        try {
            $this->migration->up();
            $this->fail('The migration accepted active duplicates.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Duplicate active companies_review_types', $e->getMessage());
            $this->assertStringContainsString('"row_ids":"1,2"', $e->getMessage());
        }
        $this->assertSame($before, CompanyReviewType::orderBy('id')->get()->toArray());
        $this->assertFalse(DB::connection('content_engine')->getSchemaBuilder()->hasColumn(
            'companies_review_types',
            'active_unique_key'
        ));
    }
}
