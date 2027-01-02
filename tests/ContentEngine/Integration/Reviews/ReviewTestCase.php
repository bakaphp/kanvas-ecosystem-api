<?php

declare(strict_types=1);

namespace Tests\ContentEngine\Integration\Reviews;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Kanvas\ContentEngine\Reviews\Models\ReviewType;
use Tests\TestCase;

abstract class ReviewTestCase extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as beginTransactions;
    }

    protected $connectionsToTransact = [null, 'ecosystem', 'content_engine'];
    protected array $input;
    protected Migration $migration;

    public function beginDatabaseTransaction(): void
    {
        // ContentEngine isn't provisioned by migrate-all-kanvas. Use isolated test tables
        // on the test server, never DDL on the configured external database.
        $config = config('database.connections.mysql');
        $config['prefix'] = 'reviews_' . bin2hex(random_bytes(6)) . '_';
        config(['database.connections.content_engine' => $config]);
        DB::purge('content_engine');
        $db = DB::connection('content_engine');
        $schema = $db->getSchemaBuilder();
        $schema->create('review_types', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('apps_id');
            $table->string('name');
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();
        });
        $schema->create('companies_review_types', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('companies_id');
            $table->unsignedBigInteger('companies_branches_id');
            $table->unsignedBigInteger('review_types_id');
            $table->string('link');
            $table->json('config')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();
        });

        $this->migration = require database_path(
            'migrations/ContentEngine/2026_12_31_000001_add_active_unique_index_to_companies_review_types.php'
        );
        $this->migration->up();

        $type = ReviewType::create(['name' => 'Sample']);
        $company = auth()->user()->getCurrentCompany();
        $this->input = [
            'companies_id' => $company->getId(),
            'companies_branches_id' => $company->branches()->notDeleted()->firstOrFail()->getId(),
            'review_types_id' => $type->getId(),
            'link' => 'https://example.test/review',
        ];

        $this->beginTransactions();
        $this->beforeApplicationDestroyed(function () use ($schema): void {
            $schema->drop('companies_review_types');
            $schema->drop('review_types');
        });
    }
}
