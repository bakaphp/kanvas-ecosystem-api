<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'hr';

    public function up(): void
    {
        Schema::connection('hr')->table('meetings', function (Blueprint $table) {
            $table->string('visibility', 16)->default('private')->after('status');
            $table->index(['apps_id', 'companies_id', 'visibility'], 'meetings_visibility_idx');
        });

        Schema::connection('hr')->create('meeting_shares', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('meetings_id');
            // Users live on the ecosystem connection: ids the actions validate, no foreign keys.
            // A share names a user or, for a guest who is not one, an email; never both.
            $table->unsignedBigInteger('users_id')->nullable();
            $table->string('email', 191)->nullable();
            $table->unsignedBigInteger('shared_by_users_id');
            // SHA-256 of the guest's link token. The token itself is handed out once and never stored.
            $table->char('token_hash', 64)->nullable()->unique('meeting_shares_token_unique');
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            // A unique key lets any number of NULLs through, which is what keeps the two kinds apart.
            $table->unique(['meetings_id', 'users_id'], 'meeting_shares_user_unique');
            $table->unique(['meetings_id', 'email'], 'meeting_shares_email_unique');
            $table->index('users_id', 'meeting_shares_user_idx');
            $table->foreign('meetings_id', 'meeting_shares_meeting_fk')->references('id')->on('meetings');
        });
    }

    public function down(): void
    {
        Schema::connection('hr')->dropIfExists('meeting_shares');

        Schema::connection('hr')->table('meetings', function (Blueprint $table) {
            $table->dropIndex('meetings_visibility_idx');
            $table->dropColumn('visibility');
        });
    }
};
