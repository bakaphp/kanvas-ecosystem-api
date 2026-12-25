<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The files a developer is handed on day one (`.env` and the like), per agent and repository, written
 * into each of that agent's checkouts of the repository. `files` is encrypted with the app key, so a
 * database dump alone does not hand them over.
 */
return new class () extends Migration {
    protected $connection = 'intelligence';

    public function up(): void
    {
        Schema::connection('intelligence')->create('agent_coding_repository_secrets', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('apps_id');
            $table->unsignedBigInteger('companies_id');
            $table->unsignedBigInteger('agent_id');
            $table->string('repo_slug', 191);
            $table->longText('files');
            $table->unsignedBigInteger('users_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();

            $table->unique(['agent_id', 'repo_slug'], 'agent_repo_unique');
            $table->index(['apps_id', 'companies_id'], 'tenant_idx');
        });
    }

    public function down(): void
    {
        Schema::connection('intelligence')->dropIfExists('agent_coding_repository_secrets');
    }
};
