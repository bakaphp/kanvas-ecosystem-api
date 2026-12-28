<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A machine enrolled through kanvas-agent: no SSH key, a hashed machine token instead, the person who
 * enrolled it, whether the whole company or only that person may use it, and what it reported it has.
 * `workspace_root` is the machine's own folder for coding work; null keeps the app-wide setting.
 */
return new class () extends Migration {
    protected $connection = 'intelligence';

    public function up(): void
    {
        Schema::connection('intelligence')->table('agent_machines', function (Blueprint $table): void {
            $table->unsignedBigInteger('users_id')->nullable()->after('companies_id')->index();
            $table->string('scope', 16)->default('company')->after('users_id');
            $table->char('runner_token_hash', 64)->nullable()->unique()->after('runtime');
            $table->string('runner_agent_version', 32)->nullable()->after('runner_token_hash');
            $table->json('runner_capabilities')->nullable()->after('runner_agent_version');
            $table->string('workspace_root', 255)->nullable()->after('runner_capabilities');
        });
    }

    public function down(): void
    {
        Schema::connection('intelligence')->table('agent_machines', function (Blueprint $table): void {
            $table->dropUnique(['runner_token_hash']);
            $table->dropIndex(['users_id']);
            $table->dropColumn(['users_id', 'scope', 'runner_token_hash', 'runner_agent_version', 'runner_capabilities', 'workspace_root']);
        });
    }
};
