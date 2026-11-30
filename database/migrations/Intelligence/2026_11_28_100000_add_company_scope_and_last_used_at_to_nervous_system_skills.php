<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A soft-deleted row leaves its `live_*` column NULL, so any number of deleted rows coexist while two
 * live rows still collide. The old `(agent_id, skill_id, is_deleted)` key allowed one deleted grant per
 * pair, so a second revoke of the same skill failed on it.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('intelligence')->table('nervous_system_skills', function (Blueprint $table) {
            $table->unsignedBigInteger('companies_id')->default(0)->after('apps_id');
            $table->string('live_name', 128)->nullable()->virtualAs('IF(is_deleted = 0, name, NULL)');
            $table->unique(['apps_id', 'companies_id', 'live_name'], 'skills_live_name_unique');
        });

        Schema::connection('intelligence')->table('nervous_system_agent_skills', function (Blueprint $table) {
            $table->timestamp('last_used_at')->nullable()->after('expires_at');
            $table->unsignedBigInteger('live_skill_id')->nullable()->virtualAs('IF(is_deleted = 0, skill_id, NULL)');
            $table->unique(['agent_id', 'live_skill_id'], 'agent_live_skill_unique');
            $table->dropUnique('agent_skill_unique');
        });
    }

    public function down(): void
    {
        Schema::connection('intelligence')->table('nervous_system_agent_skills', function (Blueprint $table) {
            $table->unique(['agent_id', 'skill_id', 'is_deleted'], 'agent_skill_unique');
            $table->dropUnique('agent_live_skill_unique');
            $table->dropColumn(['live_skill_id', 'last_used_at']);
        });

        Schema::connection('intelligence')->table('nervous_system_skills', function (Blueprint $table) {
            $table->dropUnique('skills_live_name_unique');
            $table->dropColumn(['live_name', 'companies_id']);
        });
    }
};
